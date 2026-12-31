/**
 * SmackChat on-device AI worker (Transformers.js).
 *
 * Used only when Chrome's built-in Gemini Nano is unavailable or fails at runtime.
 * Every byte of inference happens here, in the browser — message text never leaves
 * the device and never touches the SmackChat API.
 *
 * The worker loads exactly one model, chosen by `ai.js` and sent in `init`. When a
 * model cannot start (ONNX `std::bad_alloc`, no WebGPU, …) the page terminates this
 * worker and starts a fresh one for the next candidate: a new worker gets a clean
 * WASM heap, so one failed session cannot break the next attempt. The page also
 * terminates an idle worker on phones; WASM memory never shrinks, so ending the
 * worker is the only way to give the memory back.
 */

import { isBroken } from '../lib/aiText.js';

const FALLBACK_MODEL = {
    id: 'onnx-community/SmolLM2-360M-Instruct-ONNX',
    label: 'SmolLM2 360M',
};

let device = { isIos: false, isMobile: false };
let spec = null;
let transformers = null;
let activePipeline = null;
let loadingPromise = null;
let loadingLabel = FALLBACK_MODEL.label;
const fileProgress = new Map();
let lastPercent = 0;

function post(message) {
    self.postMessage(message);
}

function messageFor(error) {
    return String(error?.message || error || 'On-device model failed.');
}

function activeSpec() {
    return spec || { modelId: FALLBACK_MODEL.id, modelLabel: FALLBACK_MODEL.label, device: 'wasm', dtype: 'q8' };
}

function isSafari() {
    const ua = typeof navigator !== 'undefined' ? navigator.userAgent : '';

    return /safari/i.test(ua) && !/chrome|chromium|crios|fxios|edg|firefox|android/i.test(ua);
}

function isFirefox() {
    const ua = typeof navigator !== 'undefined' ? navigator.userAgent : '';

    return /firefox|fxios/i.test(ua);
}

function reportProgress(info) {
    if (info?.status !== 'progress' || !info.file) {
        return;
    }

    // Count only the weights. Config and tokenizer files finish first and would show
    // 100% before the real download starts, then the bar would drop back to 0%.
    if (!/\.onnx(_data(_\d+)?)?$/i.test(info.file)) {
        return;
    }

    fileProgress.set(info.file, {
        loaded: Number(info.loaded) || 0,
        total: Number(info.total) || 0,
    });

    let loaded = 0;
    let total = 0;

    for (const item of fileProgress.values()) {
        loaded += item.loaded;
        total += item.total;
    }

    const percent = total > 0 ? Math.round((loaded / total) * 100) : 0;
    lastPercent = Math.max(lastPercent, Math.min(99, percent));

    post({
        type: 'download-progress',
        percent: lastPercent,
        statusText: `Fetching ${loadingLabel} model files…`,
    });
}

async function loadPipeline() {
    if (activePipeline) {
        return activePipeline;
    }

    if (!loadingPromise) {
        loadingPromise = buildPipeline().finally(() => {
            loadingPromise = null;
        });
    }

    return loadingPromise;
}

async function webgpuDtype() {
    try {
        const adapter = await navigator.gpu?.requestAdapter?.();

        return adapter?.features?.has('shader-f16') ? 'q4f16' : 'q4';
    } catch {
        return 'q4';
    }
}

/**
 * Compiles the WebGPU shaders with a few words, so the first real answer does not wait for it, and looks at what
 * came out: on some graphics chips a model loads and then writes one character over and over.
 */
async function tryOut(pipeline) {
    const output = await pipeline(
        [{ role: 'user', content: 'Say in one sentence what a calendar is for.' }],
        { max_new_tokens: 14, do_sample: false },
    );
    const text = String(output?.[0]?.generated_text?.at?.(-1)?.content || '');

    if (isBroken(text)) {
        throw new Error('This model does not work on the graphics chip of this device.');
    }
}

async function buildPipeline() {
    // Pulled in lazily so a device that never needs this worker never fetches the bundle.
    transformers ??= await import('@huggingface/transformers');
    transformers.env.allowLocalModels = false;
    transformers.env.useBrowserCache = true;

    // Phones, Safari, and Firefox keep a tighter lid on worker memory than desktop
    // Chrome; one wasm thread avoids multiplying the buffers a single session needs.
    if (device.isMobile || device.isIos || isSafari() || isFirefox()) {
        try {
            transformers.env.backends.onnx.wasm.numThreads = 1;
        } catch {
            /* older runtime without a configurable wasm backend */
        }
    }

    const active = activeSpec();
    loadingLabel = active.modelLabel;
    fileProgress.clear();
    lastPercent = 0;

    const options = {
        dtype: active.device === 'webgpu'
            ? (active.dtype === 'q4f16' ? await webgpuDtype() : active.dtype || 'q4')
            : active.dtype || 'q8',
        device: active.device,
        progress_callback: reportProgress,
    };

    if (active.device !== 'webgpu') {
        // WASM sessions are the memory-constrained path: skip ORT's pre-allocated arena
        // and per-shape memory pattern so the model fits on low-memory machines.
        options.session_options = {
            enableCpuMemArena: false,
            enableMemPattern: false,
        };
    }

    post({
        type: 'download-progress',
        percent: 0,
        statusText: `Loading ${active.modelLabel} on this device…`,
    });

    const pipeline = await transformers.pipeline('text-generation', active.modelId, options);

    if (active.device === 'webgpu') {
        await tryOut(pipeline);
    }

    activePipeline = pipeline;
    post({ type: 'download-complete' });

    return activePipeline;
}

async function disposePipeline() {
    const pipeline = activePipeline;
    activePipeline = null;
    fileProgress.clear();

    if (!pipeline) {
        return;
    }

    try {
        await pipeline.dispose?.();
    } catch {
        /* the runtime may already be gone after a tab freeze */
    }

    post({ type: 'unloaded' });
}

function clampTokens(value) {
    const tokens = Number(value) || 220;

    return Math.max(32, Math.min(900, Math.round(tokens)));
}

async function generate({ requestId, messages, maxNewTokens, maxChars }) {
    const pipeline = await loadPipeline();
    const { TextStreamer } = transformers;
    const cap = Number(maxChars) || 6000;
    const trimmed = (Array.isArray(messages) ? messages : []).map((message) => {
        const content = String(message?.content ?? '');
        const bounded = content.length > cap ? content.slice(content.length - cap) : content;

        // Examples are turns of the model itself: as words of the person it would answer them.
        return { role: ['system', 'assistant'].includes(message?.role) ? message.role : 'user', content: bounded };
    });

    let streamed = '';
    const streamer = new TextStreamer(pipeline.tokenizer, {
        skip_prompt: true,
        skip_special_tokens: true,
        callback_function: (text) => {
            if (!text) {
                return;
            }

            streamed += text;
            post({ type: 'chunk', requestId, text });
        },
    });

    const output = await pipeline(trimmed, {
        max_new_tokens: clampTokens(maxNewTokens),
        do_sample: false,
        // Small models fall into repeating a line. More than this and they avoid the names they were given.
        repetition_penalty: 1.05,
        // Of a model that can think first: the answer at once.
        tokenizer_encode_kwargs: { enable_thinking: false },
        streamer,
    });

    const generated = output?.[0]?.generated_text;
    const text = Array.isArray(generated)
        ? String(generated.at(-1)?.content || '')
        : String(generated || '');

    post({ type: 'done', requestId, text: (text || streamed).trim() });
}

self.addEventListener('message', async (event) => {
    const data = event.data || {};

    if (data.type === 'init') {
        device = { isIos: !!data.isIos, isMobile: !!data.isMobile };
        spec = {
            modelId: String(data.modelId || FALLBACK_MODEL.id),
            modelLabel: String(data.modelLabel || FALLBACK_MODEL.label),
            device: data.device === 'webgpu' ? 'webgpu' : 'wasm',
            dtype: ['q4', 'q4f16', 'q8'].includes(data.dtype) ? data.dtype : null,
        };
        return;
    }

    if (data.type === 'load') {
        try {
            await loadPipeline();
        } catch (error) {
            post({ type: 'load-error', message: messageFor(error) });
        }
        return;
    }

    if (data.type === 'generate') {
        try {
            await generate(data);
        } catch (error) {
            post({ type: 'error', requestId: data.requestId, message: messageFor(error) });
        }
        return;
    }

    if (data.type === 'unload') {
        await disposePipeline();
    }
});

self.addEventListener('unhandledrejection', (event) => {
    post({ type: 'load-error', message: messageFor(event.reason) });
});
