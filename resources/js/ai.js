/**
 * On-device AI for SmackChat — capability waterfall.
 *
 * Tier 1: Chrome built-in Gemini Nano, through its Prompt API (`LanguageModel`). What it is told comes from
 *         lib/aiText.js, as for the other models: the browser's own Summarizer and Rewriter know neither who
 *         is writing nor what was said.
 * Tier 2: Transformers.js Web Worker (`resources/js/workers/ai.worker.js`) on every
 *         device that cannot run Gemini Nano — iOS Safari, Chrome on iOS, Android,
 *         Firefox, macOS Safari, older or enterprise-blocked Chrome.
 *
 * All inference runs on the device. Message text is end-to-end encrypted and is never
 * posted to the SmackChat API; the only network traffic here is the one-time model
 * download, cached in `CacheStorage` for the next session.
 */

import { reactive } from 'vue';
import { agentPlanInstruction } from '@/agent';
import {
    asList,
    claimsIn,
    cleanAnswer,
    factsFor,
    groundedPoints,
    holdLinks,
    inPieces,
    inventedIn,
    isBroken,
    isNoRewrite,
    isTalk,
    keyLines,
    kindFor,
    lostFrom,
    mendMentions,
    putLinks,
    rewriteKind,
    rewritePrompt,
    rewriteTokens,
    summaryPrompt,
    transcriptLines,
    transcriptParts,
    withLeftOut,
    withoutSentences,
    worthReading,
    writePrompt,
} from '@/lib/aiText';

const NANO_FAILED_KEY = 'smack.ai.nanoFailed';
const LOCAL_ENABLED_KEY = 'smack.ai.localFallbackEnabled';
const LOCAL_READY_KEY = 'smack.ai.localFallbackReady';
const LOCAL_TIER_KEY = 'smack.ai.localTier';
const LOCAL_HINT_KEY = 'smack.ai.localHint';
const LOCAL_MODEL_KEY = 'smack.ai.localModel';
const LOCAL_ATTEMPT_KEY = 'smack.ai.localAttempt';
const LOCAL_BLOCKED_KEY = 'smack.ai.localBlocked';
const LOCAL_CACHE_NAME = 'transformers-cache';
const LOCAL_HASH_CACHE_NAME = 'experimental_transformers-hash-cache';
const THREAD_SUMMARY_CACHE_PREFIX = 'smack.ai.threadSummary.v2.';

const TOKEN_PREFIX = '__SMACK_TOKEN_';
const TOKEN_SUFFIX = '__';

const NANO_SURFACES = ['LanguageModel'];
/** What Chrome asks for before it says whether it can. It answers in the language it is written to all the same. */
const NANO_LANGUAGES = {
    expectedInputs: [{ type: 'text', languages: ['en'] }],
    expectedOutputs: [{ type: 'text', languages: ['en'] }],
};

const UNAVAILABLE = 'unavailable';
const AVAILABLE = 'available';
const DOWNLOADABLE = 'downloadable';
const DOWNLOADING = 'downloading';

const GEMINI_HINT = 'Built-in Browser Model';

/**
 * Local models, largest first. Each attempt runs in a fresh worker.
 *
 * `bytes` is the real size of the ONNX weights for the dtype each device loads
 * (WebGPU: q4f16, WASM: q8). Transformers.js holds the whole file in memory, writes a
 * copy into CacheStorage, and ONNX copies it again into the WASM heap, so peak memory
 * is roughly 2–3× this number. That is what killed phone tabs: iOS Safari and most
 * Android phones cannot spare ~1 GB for one tab.
 */
const LOCAL_MODELS = {
    // Qwen2.5 1.5B stood here. Its half-precision weights run over on some graphics chips, Apple's among them,
    // and then it writes nothing but "!!!!". Qwen3 1.7B is too large for a browser to start.
    large: {
        id: 'onnx-community/gemma-3-1b-it-ONNX',
        label: 'Gemma 3 1B',
        bytes: { webgpu: 763e6 },
    },
    small: {
        id: 'onnx-community/Qwen2.5-0.5B-Instruct',
        label: 'Qwen2.5 0.5B',
        bytes: { webgpu: 483e6, wasm: 512e6 },
    },
    tiny: {
        id: 'onnx-community/SmolLM2-360M-Instruct-ONNX',
        label: 'SmolLM2 360M',
        bytes: { wasm: 363e6 },
    },
    micro: {
        id: 'onnx-community/SmolLM2-135M-Instruct-ONNX',
        label: 'SmolLM2 135M',
        bytes: { wasm: 136e6 },
    },
};

const DTYPE_FOR_DEVICE = { webgpu: 'q4f16', wasm: 'q8' };

function formatBytes(bytes) {
    return bytes >= 1e9 ? `~${(bytes / 1e9).toFixed(1)} GB` : `~${Math.round(bytes / 10e6) * 10} MB`;
}

function makeStep(model, device) {
    const bytes = model.bytes[device] || 0;

    return {
        model: { id: model.id, label: model.label, size: formatBytes(bytes) },
        device,
        dtype: DTYPE_FOR_DEVICE[device],
        bytes,
    };
}

function stepKey(step) {
    return step ? `${step.model.id}|${step.device}|${step.dtype}` : '';
}

/** Reactive status shared by every screen that offers on-device AI. */
export const ai = reactive({
    engine: UNAVAILABLE,
    modelState: 'not-downloaded',
    downloadPercent: 0,
    downloadLabel: '',
    modelSizeHint: '',
    isGenerating: false,
    isMobile: false,
    isIos: false,
    hasLocalCache: false,
});

function storageGet(key) {
    try {
        return localStorage.getItem(key);
    } catch {
        return null;
    }
}

function storageSet(key, value) {
    try {
        localStorage.setItem(key, value);
    } catch {
        /* storage can be blocked or full */
    }
}

function storageRemove(key) {
    try {
        localStorage.removeItem(key);
    } catch {
        /* ignore */
    }
}

function clampPercent(value) {
    const percent = Math.round(Number(value) || 0);

    return Math.max(0, Math.min(100, percent));
}

/* ------------------------------------------------------------------ */
/* Capability detection                                                */
/* ------------------------------------------------------------------ */

function apiSurface(name) {
    if (typeof self === 'undefined') {
        return null;
    }

    if (
        typeof self[name] === 'function'
        || (self[name] && (typeof self[name].create === 'function' || typeof self[name].availability === 'function'))
    ) {
        return self[name];
    }

    const map = { LanguageModel: self.ai?.languageModel || self.ai?.assistant };

    return map[name] || null;
}

function normalizeAvailability(value) {
    if (value == null) {
        return UNAVAILABLE;
    }

    if (typeof value === 'string') {
        const key = value.toLowerCase();
        if (key === 'readily' || key === AVAILABLE) return AVAILABLE;
        if (key === 'after-download' || key === DOWNLOADABLE) return DOWNLOADABLE;
        if (key === DOWNLOADING) return DOWNLOADING;
        if (key === 'no' || key === UNAVAILABLE) return UNAVAILABLE;
        return value;
    }

    if (typeof value === 'object') {
        if (value.available) {
            return normalizeAvailability(value.available);
        }
        if (value.default) {
            return normalizeAvailability(value.default);
        }
    }

    return UNAVAILABLE;
}

function isUsable(status) {
    return status === AVAILABLE || status === DOWNLOADABLE || status === DOWNLOADING;
}

async function probeAvailability(surface) {
    if (!surface) {
        return UNAVAILABLE;
    }

    try {
        if (typeof surface.availability === 'function') {
            return normalizeAvailability(await surface.availability(NANO_LANGUAGES));
        }

        if (typeof surface.capabilities === 'function') {
            return normalizeAvailability(await surface.capabilities());
        }
    } catch {
        return UNAVAILABLE;
    }

    if (typeof surface.create === 'function') {
        return DOWNLOADABLE;
    }

    return UNAVAILABLE;
}

function detectDevice() {
    if (typeof navigator === 'undefined') {
        return;
    }

    const ua = navigator.userAgent || '';
    // iPadOS reports a desktop Mac UA; touch points tell it apart from a real Mac.
    ai.isIos = /iPad|iPhone|iPod/i.test(ua)
        || (/Macintosh/i.test(ua) && navigator.maxTouchPoints > 1);
    ai.isMobile = ai.isIos || /Android|Mobile|IEMobile|Opera Mini/i.test(ua);
}

function isSafariBrowser() {
    if (typeof navigator === 'undefined') {
        return false;
    }

    const ua = navigator.userAgent || '';

    return /safari/i.test(ua) && !/chrome|chromium|crios|fxios|edg|firefox|android/i.test(ua);
}

function hintFor(step) {
    const where = ai.isIos ? 'iOS' : ai.isMobile ? 'Android' : 'Desktop';

    return `${step.model.size} (${where} Local)`;
}

function isPrimaryModel(model) {
    return model?.id === fullLadder()[0]?.model.id;
}

function deviceMemoryGb() {
    const value = Number(typeof navigator !== 'undefined' ? navigator.deviceMemory : 0);

    return Number.isFinite(value) && value > 0 ? value : 0;
}

/**
 * Every model attempt for this browser, fastest viable first, before crash blocks.
 *
 * Phones run WASM only. Mobile WebGPU drivers crash the GPU process or return garbage
 * with f16 weights, and a crash there takes the whole tab down with no chance to fall
 * back. iPhone gets the 135M model: Safari kills a tab long before the 360M weights
 * (×3 while loading) fit. Android gets the 360M model only when the browser reports
 * 6 GB or more of RAM.
 */
function fullLadder() {
    const gpu = typeof navigator !== 'undefined' && !!navigator.gpu;
    const lite = storageGet(LOCAL_TIER_KEY) === 'lite';

    if (ai.isIos) {
        return [makeStep(LOCAL_MODELS.micro, 'wasm')];
    }

    if (ai.isMobile) {
        return deviceMemoryGb() >= 6
            ? [makeStep(LOCAL_MODELS.tiny, 'wasm'), makeStep(LOCAL_MODELS.micro, 'wasm')]
            : [makeStep(LOCAL_MODELS.micro, 'wasm')];
    }

    if (!gpu || isSafariBrowser()) {
        return [makeStep(LOCAL_MODELS.tiny, 'wasm'), makeStep(LOCAL_MODELS.micro, 'wasm')];
    }

    return [
        ...(lite ? [] : [makeStep(LOCAL_MODELS.large, 'webgpu')]),
        makeStep(LOCAL_MODELS.small, 'webgpu'),
        makeStep(LOCAL_MODELS.tiny, 'wasm'),
        makeStep(LOCAL_MODELS.micro, 'wasm'),
    ];
}

/** The ladder minus any model that crashed this page before. */
function localLadder() {
    const blocked = blockedSteps();

    return fullLadder().filter((step) => !blocked.includes(stepKey(step)));
}

/** The stored model, only when it is still a valid choice for this device. */
function storedStep() {
    try {
        const stored = JSON.parse(storageGet(LOCAL_MODEL_KEY) || 'null');

        // Entries from before dtypes were stored: WebGPU already used q4f16, so those
        // installs stay valid. Old WASM installs used q4, which is no longer loaded.
        const dtype = stored?.dtype || (stored?.device === 'webgpu' ? 'q4f16' : '');

        if (!stored?.id || !stored?.device || !dtype) {
            return null;
        }

        return localLadder().find((step) => stepKey(step) === `${stored.id}|${stored.device}|${dtype}`) || null;
    } catch {
        return null;
    }
}

function selectedStep() {
    return storedStep() || localLadder()[0];
}

/* ------------------------------------------------------------------ */
/* Crash guard                                                         */
/* ------------------------------------------------------------------ */

/*
 * When a phone runs out of memory it kills the tab, not the worker, so no error ever
 * reaches this code and the next attempt would crash the same way. Before loading or
 * generating, the step is written to localStorage; a clean finish, navigation
 * (`pagehide`), or the tab going to the background removes it. If the page boots and
 * finds it still there, that model crashed the visible tab and is skipped from now on.
 */

function blockedSteps() {
    try {
        const list = JSON.parse(storageGet(LOCAL_BLOCKED_KEY) || '[]');

        return Array.isArray(list) ? list : [];
    } catch {
        return [];
    }
}

let attemptActive = null;

function beginAttempt(step, phase) {
    attemptActive = { key: stepKey(step), phase };
    storageSet(LOCAL_ATTEMPT_KEY, JSON.stringify(attemptActive));
}

function endAttempt() {
    attemptActive = null;
    storageRemove(LOCAL_ATTEMPT_KEY);
}

function reconcileCrashedAttempt() {
    let attempt = null;

    try {
        attempt = JSON.parse(storageGet(LOCAL_ATTEMPT_KEY) || 'null');
    } catch {
        attempt = null;
    }

    storageRemove(LOCAL_ATTEMPT_KEY);

    if (!attempt?.key) {
        return;
    }

    const blocked = blockedSteps();

    if (!blocked.includes(attempt.key)) {
        blocked.push(attempt.key);
        storageSet(LOCAL_BLOCKED_KEY, JSON.stringify(blocked));
    }

    try {
        const stored = JSON.parse(storageGet(LOCAL_MODEL_KEY) || 'null');

        if (stored && `${stored.id}|${stored.device}|${stored.dtype}` === attempt.key) {
            storageRemove(LOCAL_READY_KEY);
            storageRemove(LOCAL_MODEL_KEY);
            storageRemove(LOCAL_HINT_KEY);
        }
    } catch {
        /* ignore */
    }
}

if (typeof window !== 'undefined') {
    // A navigation or reload is not a crash.
    window.addEventListener('pagehide', () => storageRemove(LOCAL_ATTEMPT_KEY));
}

if (typeof document !== 'undefined') {
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') {
            // A phone may kill a background tab for any reason; do not blame the model.
            storageRemove(LOCAL_ATTEMPT_KEY);
            lastWorkerSignal = Date.now();

            if (ai.isMobile && !isWorkerBusy()) {
                stopWorker();
            }

            return;
        }

        lastWorkerSignal = Date.now();

        if (attemptActive) {
            storageSet(LOCAL_ATTEMPT_KEY, JSON.stringify(attemptActive));
        }
    });
}

function localModelHint() {
    const stored = storageGet(LOCAL_HINT_KEY);

    if (stored && storedStep()) {
        return stored;
    }

    const step = selectedStep();

    return step ? hintFor(step) : '';
}

function localEngineSupported() {
    return typeof Worker !== 'undefined' && typeof WebAssembly !== 'undefined';
}

async function hasLocalModelCache() {
    if (typeof caches === 'undefined') {
        return false;
    }

    try {
        const keys = await caches.keys();

        return keys.includes(LOCAL_CACHE_NAME);
    } catch {
        return false;
    }
}

async function detectNano() {
    if (storageGet(NANO_FAILED_KEY) === 'true') {
        return { usable: false, ready: false };
    }

    const statuses = await Promise.all(NANO_SURFACES.map((name) => probeAvailability(apiSurface(name))));

    return {
        usable: statuses.some(isUsable),
        ready: statuses.includes(AVAILABLE),
    };
}

async function useLocalFallback() {
    ai.downloadPercent = 0;
    ai.downloadLabel = '';

    reconcileCrashedAttempt();

    if (!localEngineSupported() || !localLadder().length) {
        ai.engine = UNAVAILABLE;
        ai.modelState = UNAVAILABLE;
        ai.modelSizeHint = '';
        return;
    }

    // A model chosen by an older build (e.g. Qwen 0.5B on Android WebGPU) or one that
    // has since crashed this device is no longer valid: forget it and free its space.
    if (storageGet(LOCAL_MODEL_KEY) && !storedStep()) {
        try {
            const stale = JSON.parse(storageGet(LOCAL_MODEL_KEY) || 'null');
            await pruneLocalModels([stale?.id]);
        } catch {
            /* ignore */
        }

        storageRemove(LOCAL_MODEL_KEY);
        storageRemove(LOCAL_READY_KEY);
        storageRemove(LOCAL_HINT_KEY);
    }

    ai.engine = 'transformers-local';
    ai.modelSizeHint = localModelHint();

    const cached = await hasLocalModelCache();
    const flagged = storageGet(LOCAL_READY_KEY) === 'true' && !!storedStep();
    const enabled = storageGet(LOCAL_ENABLED_KEY) === 'true';

    if (flagged && !cached) {
        storageRemove(LOCAL_READY_KEY);
    }

    ai.hasLocalCache = cached;
    ai.modelState = cached && flagged && enabled ? 'ready' : 'not-downloaded';
    ai.downloadPercent = ai.modelState === 'ready' ? 100 : 0;
}

let detection = null;

/**
 * Detect the best engine for this device. Safe to call from every screen; the
 * probe only runs once per page load.
 */
export function initAiCapabilities() {
    detection ??= detectCapabilities().catch((error) => {
        detection = null;
        throw error;
    });

    return detection;
}

async function detectCapabilities() {
    detectDevice();

    const nano = await detectNano();

    if (nano.usable) {
        ai.engine = 'gemini-nano';
        ai.modelState = nano.ready ? 'ready' : 'not-downloaded';
        ai.modelSizeHint = GEMINI_HINT;
        ai.downloadPercent = nano.ready ? 100 : 0;
        ai.downloadLabel = '';

        return ai;
    }

    await useLocalFallback();

    return ai;
}

export function aiEngineLabel() {
    if (ai.engine === 'gemini-nano') {
        return 'Chrome Built-in Gemini Nano';
    }

    if (ai.engine === 'transformers-local') {
        return `On-Device Local AI (${ai.modelSizeHint})`;
    }

    return 'Unavailable in this browser';
}

export function aiReadyBadge() {
    if (ai.modelState !== 'ready') {
        return '';
    }

    if (ai.engine === 'gemini-nano') {
        return '⚡ Gemini Nano Ready';
    }

    return ai.engine === 'transformers-local' ? '🔒 Offline AI Ready' : '';
}

/* ------------------------------------------------------------------ */
/* One-time download                                                   */
/* ------------------------------------------------------------------ */

function downloadRequiredError(cause) {
    const error = new Error('The offline AI model still needs to be downloaded once on this device.');
    error.code = 'model-download-required';
    error.cause = cause;

    return error;
}

export function isDownloadRequired(error) {
    return error?.code === 'model-download-required';
}

function nanoMonitor(onDownloadProgress) {
    return (monitor) => {
        monitor.addEventListener('downloadprogress', (event) => {
            const loaded = Number(event?.loaded);
            const total = Number(event?.total);
            let ratio = Number.isFinite(loaded) ? loaded : 0;

            if (Number.isFinite(total) && total > 0) {
                ratio = loaded / total;
            } else if (ratio > 1) {
                ratio /= 100;
            }

            const percent = clampPercent(ratio * 100);
            ai.downloadPercent = percent;
            ai.downloadLabel = `Downloading Gemini Nano to browser (one-time setup): ${percent}%`;
            onDownloadProgress?.(percent);
        });
    };
}

function markNanoReady() {
    ai.engine = 'gemini-nano';
    ai.modelState = 'ready';
    ai.modelSizeHint = GEMINI_HINT;
    ai.downloadPercent = 100;
    ai.downloadLabel = '';
}

async function downloadNano() {
    ai.modelState = 'downloading';
    ai.downloadPercent = 0;
    ai.downloadLabel = 'Downloading Gemini Nano to browser (one-time setup): 0%';

    let downloadable = null;

    for (const name of NANO_SURFACES) {
        const surface = apiSurface(name);

        if (!surface) {
            continue;
        }

        const status = await probeAvailability(surface);

        if (status === AVAILABLE) {
            markNanoReady();
            return;
        }

        if (isUsable(status) && !downloadable) {
            downloadable = surface;
        }
    }

    if (!downloadable) {
        throw new Error('Chrome built-in AI is not available on this device.');
    }

    const session = await downloadable.create({ ...NANO_LANGUAGES, monitor: nanoMonitor() });
    destroySession(session);
    markNanoReady();
}

function setLocalLabel(percent) {
    ai.downloadLabel = `Downloading offline AI model (${ai.modelSizeHint}, one-time setup): ${percent}%`;
}

function markLocalReady(step) {
    storageSet(LOCAL_ENABLED_KEY, 'true');
    storageSet(LOCAL_READY_KEY, 'true');
    storageSet(LOCAL_MODEL_KEY, JSON.stringify({
        id: step.model.id,
        label: step.model.label,
        size: step.model.size,
        device: step.device,
        dtype: step.dtype,
    }));
    storageSet(LOCAL_HINT_KEY, hintFor(step));
    storageSet(LOCAL_TIER_KEY, isPrimaryModel(step.model) ? 'full' : 'lite');

    ai.modelSizeHint = hintFor(step);
    ai.modelState = 'ready';
    ai.downloadPercent = 100;
    ai.downloadLabel = '';
    ai.hasLocalCache = true;
}

async function failoverToLocal() {
    storageSet(NANO_FAILED_KEY, 'true');
    await useLocalFallback();
}

async function pruneLocalModels(ids) {
    const unique = [...new Set(ids)].filter(Boolean);

    if (!unique.length || typeof caches === 'undefined') {
        return;
    }

    try {
        const cache = await caches.open(LOCAL_CACHE_NAME);

        for (const request of await cache.keys()) {
            if (unique.some((id) => request.url.includes(id))) {
                await cache.delete(request);
            }
        }
    } catch {
        /* pruning is best effort */
    }
}

function loadLocalStep(step) {
    const target = ensureWorker(step);

    return new Promise((resolve, reject) => {
        pendingDownload = { resolve, reject };
        lastWorkerSignal = Date.now();
        armWatchdog();
        target.postMessage({ type: 'load' });
    });
}

async function hasCachedModel(id) {
    if (typeof caches === 'undefined') {
        return false;
    }

    try {
        const cache = await caches.open(LOCAL_CACHE_NAME);

        return (await cache.keys()).some((request) => request.url.includes(id) && request.url.includes('.onnx'));
    } catch {
        return false;
    }
}

/** Throws when the browser clearly has no room for this model's weights. */
async function ensureStorageFor(step) {
    if (!step.bytes || typeof navigator === 'undefined' || !navigator.storage?.estimate) {
        return;
    }

    if (await hasCachedModel(step.model.id)) {
        return;
    }

    try {
        const { quota = 0, usage = 0 } = await navigator.storage.estimate();

        if (quota > 0 && quota - usage < step.bytes * 1.1) {
            const error = new Error(
                `Not enough browser storage for the offline model (${step.model.size} needed, ${formatBytes(Math.max(0, quota - usage))} free). Free some space on this device and try again.`,
            );
            error.code = 'storage';
            throw error;
        }
    } catch (error) {
        if (error?.code === 'storage') {
            throw error;
        }
        /* estimate is best effort */
    }
}

async function downloadLocal() {
    try {
        await navigator.storage?.persist?.();
    } catch {
        /* best effort: the download still works without persistence */
    }

    storageSet(LOCAL_ENABLED_KEY, 'true');

    const failed = [];
    let lastError = null;

    for (const step of localLadder()) {
        ai.modelSizeHint = hintFor(step);
        ai.modelState = 'downloading';
        ai.downloadPercent = 0;
        setLocalLabel(0);

        try {
            await ensureStorageFor(step);
            beginAttempt(step, 'load');
            await loadLocalStep(step);
            endAttempt();
            markLocalReady(step);
            await pruneLocalModels(failed.filter((id) => id !== step.model.id));

            return;
        } catch (error) {
            endAttempt();
            lastError = error;

            if (error?.code !== 'storage') {
                failed.push(step.model.id);
            }

            // Terminate the worker: the next candidate starts with a clean WASM heap and
            // the failed runtime stops holding onto memory.
            stopWorker();
            ai.downloadPercent = 0;

            await new Promise((resolve) => setTimeout(resolve, 60));
        }
    }

    ai.modelState = 'not-downloaded';
    ai.downloadPercent = 0;
    ai.downloadLabel = '';
    ai.modelSizeHint = localModelHint();

    const reason = String(lastError?.message || 'The model could not be loaded.');

    if (lastError?.code === 'storage') {
        throw lastError;
    }

    if (/bad_alloc|allocat|memory/i.test(reason)) {
        throw new Error(
            'This browser could not allocate enough memory for the offline model. Close other tabs and try again, or use Chrome to get the built-in Gemini Nano.',
        );
    }

    throw new Error(`No on-device model could start in this browser. ${reason}`);
}

/**
 * Run the one-time setup. Must be called from a user gesture for Gemini Nano.
 * @returns {Promise<typeof ai>}
 */
export async function prepareModel() {
    await initAiCapabilities();

    if (ai.engine === UNAVAILABLE) {
        throw new Error('On-device AI is unavailable in this browser.');
    }

    if (ai.modelState === 'ready') {
        return ai;
    }

    if (ai.engine === 'gemini-nano') {
        try {
            await downloadNano();
        } catch (error) {
            await failoverToLocal();

            if (ai.modelState === 'ready') {
                return ai;
            }

            throw downloadRequiredError(error);
        }

        return ai;
    }

    await downloadLocal();

    return ai;
}

export async function removeDownloadedLocalModel() {
    stopWorker();

    if (typeof caches !== 'undefined') {
        try {
            await caches.delete(LOCAL_CACHE_NAME);
        } catch {
            /* cache may be blocked */
        }

        try {
            await caches.delete(LOCAL_HASH_CACHE_NAME);
        } catch {
            /* ignore */
        }
    }

    storageRemove(LOCAL_ENABLED_KEY);
    storageRemove(LOCAL_READY_KEY);
    storageRemove(LOCAL_TIER_KEY);
    storageRemove(LOCAL_HINT_KEY);
    storageRemove(LOCAL_MODEL_KEY);
    // Deleting the model is the explicit "start over": give crashed models another try.
    storageRemove(LOCAL_BLOCKED_KEY);
    storageRemove(LOCAL_ATTEMPT_KEY);

    ai.downloadPercent = 0;
    ai.downloadLabel = '';
    ai.hasLocalCache = false;

    if (ai.engine === 'transformers-local') {
        ai.modelState = 'not-downloaded';
        ai.modelSizeHint = localModelHint();
    }
}

/**
 * Delete the cached model and immediately download the best model for this browser.
 * Used by Settings so an existing install can switch to a faster/smaller model.
 */
export async function redownloadLocalModel() {
    await removeDownloadedLocalModel();
    await prepareModel();

    return ai;
}

/* ------------------------------------------------------------------ */
/* Transformers.js worker plumbing                                     */
/* ------------------------------------------------------------------ */

let worker = null;
let workerStep = null;
let requestSeq = 0;
let pendingDownload = null;
let progressSink = null;
const requests = new Map();

/*
 * Phones suspend or kill a worker without telling the page (background tab, memory
 * pressure). Without a watchdog the promise never settles and the composer stays
 * busy, so Send is disabled until a reload. Silence is measured only while visible.
 */
const LOAD_SILENCE_MS = 150000;
const GENERATE_SILENCE_MS = 90000;
const MOBILE_IDLE_STOP_MS = 120000;

let lastWorkerSignal = Date.now();
let watchdogTimer = null;
let idleStopTimer = null;

function isWorkerBusy() {
    return !!pendingDownload || requests.size > 0;
}

function armWatchdog() {
    clearTimeout(idleStopTimer);
    idleStopTimer = null;

    if (watchdogTimer) {
        return;
    }

    watchdogTimer = setInterval(() => {
        if (!isWorkerBusy()) {
            clearInterval(watchdogTimer);
            watchdogTimer = null;
            scheduleIdleStop();
            return;
        }

        if (typeof document !== 'undefined' && document.visibilityState === 'hidden') {
            return;
        }

        const limit = pendingDownload ? LOAD_SILENCE_MS : GENERATE_SILENCE_MS;

        if (Date.now() - lastWorkerSignal > limit) {
            failWorker(new Error('The offline AI model stopped responding on this device. Try again.'), false);
        }
    }, 5000);
}

/** On a phone, free the model's memory when it has not been used for a while. */
function scheduleIdleStop() {
    clearTimeout(idleStopTimer);
    idleStopTimer = null;

    if (!ai.isMobile || !worker) {
        return;
    }

    idleStopTimer = setTimeout(() => {
        idleStopTimer = null;

        if (!isWorkerBusy()) {
            stopWorker();
        }
    }, MOBILE_IDLE_STOP_MS);
}

function ensureWorker(step) {
    if (worker && !step) {
        return worker;
    }

    if (worker) {
        worker.terminate();
        worker = null;
    }

    workerStep = step || selectedStep();

    if (!workerStep) {
        throw downloadRequiredError();
    }

    worker = new Worker(new URL('./workers/ai.worker.js', import.meta.url), { type: 'module' });
    worker.addEventListener('message', onWorkerMessage);
    worker.addEventListener('error', onWorkerError);
    worker.postMessage({
        type: 'init',
        modelId: workerStep.model.id,
        modelLabel: workerStep.model.label,
        device: workerStep.device,
        dtype: workerStep.dtype,
        isIos: ai.isIos,
        isMobile: ai.isMobile,
    });

    return worker;
}

function stopWorker() {
    clearTimeout(idleStopTimer);
    idleStopTimer = null;

    if (!worker) {
        return;
    }

    const target = worker;
    worker = null;
    workerStep = null;
    target.terminate();

    const stopped = new Error('On-device AI stopped.');

    requests.forEach((request) => request.reject(stopped));
    requests.clear();
    pendingDownload?.reject?.(stopped);
    pendingDownload = null;
    progressSink = null;
}

function settleRequest(requestId, settle) {
    const request = requests.get(requestId);

    if (!request) {
        return;
    }

    requests.delete(requestId);
    progressSink = null;
    settle(request);
}

function onWorkerMessage(event) {
    const data = event.data || {};
    lastWorkerSignal = Date.now();

    if (data.type === 'download-progress') {
        const percent = clampPercent(data.percent);
        ai.downloadPercent = percent;

        if (ai.modelState === 'downloading') {
            setLocalLabel(percent);
        }

        progressSink?.(percent);
        return;
    }

    if (data.type === 'download-complete') {
        if (workerStep) {
            markLocalReady(workerStep);
        }

        progressSink?.(100);

        const pending = pendingDownload;
        pendingDownload = null;
        pending?.resolve?.();
        return;
    }

    if (data.type === 'chunk') {
        const request = requests.get(data.requestId);

        if (request) {
            request.text += String(data.text || '');
            request.onChunk?.(request.text);
        }
        return;
    }

    if (data.type === 'done') {
        settleRequest(data.requestId, (request) => {
            request.resolve(String(data.text || request.text || '').trim());
        });
        return;
    }

    if (data.type === 'error') {
        settleRequest(data.requestId, (request) => {
            request.reject(new Error(data.message || 'On-device model failed.'));
        });
        return;
    }

    if (data.type === 'load-error') {
        const error = new Error(data.message || 'The offline AI model could not be loaded.');

        pendingDownload?.reject?.(error);
        pendingDownload = null;
        requests.forEach((request) => request.reject(error));
        requests.clear();
        progressSink = null;

        invalidateReadyModel();
    }
}

/**
 * A model that was marked ready could not be loaded in this session (cache evicted,
 * driver reset, …). Drop the ready flag so the next AI action runs setup again.
 */
function invalidateReadyModel() {
    if (ai.modelState !== 'ready') {
        return;
    }

    storageRemove(LOCAL_READY_KEY);
    ai.modelState = 'not-downloaded';
    ai.downloadPercent = 0;
    ai.downloadLabel = '';
}

function onWorkerError(event) {
    failWorker(new Error(event?.message || 'The offline AI worker stopped unexpectedly.'), true);
}

/**
 * Tear down a worker that crashed or went silent, and reject everything waiting on it.
 * `invalidate` drops the ready flag; a silent (suspended) worker keeps it, because the
 * model files are still cached and a fresh worker can load them.
 */
function failWorker(error, invalidate) {
    clearInterval(watchdogTimer);
    watchdogTimer = null;
    endAttempt();

    const target = worker;
    worker = null;
    workerStep = null;

    try {
        target?.terminate();
    } catch {
        /* already gone */
    }

    pendingDownload?.reject?.(error);
    pendingDownload = null;
    requests.forEach((request) => request.reject(error));
    requests.clear();
    progressSink = null;

    if (invalidate) {
        invalidateReadyModel();
    }
}

function localInputCap() {
    if (ai.isIos) {
        return 1800;
    }

    if (ai.isMobile) {
        return 2500;
    }

    // Prompt processing is the slow half of a summary on CPU, so only the big
    // WebGPU model gets the long window.
    return (workerStep || selectedStep())?.model?.id === LOCAL_MODELS.large.id ? 6000 : 3000;
}

function localMaxTokens(kind = 'write') {
    // A letter is a page, not a chat message. A phone writes less of it, and the person sees that.
    if (kind === 'letter') {
        return ai.isIos ? 220 : ai.isMobile ? 300 : 480;
    }

    if (kind === 'post') {
        return ai.isMobile ? 220 : 360;
    }

    const ceiling = ai.isIos ? 150 : 220;
    const wanted = kind === 'act' ? 160 : 220;

    return Math.min(wanted, ceiling);
}

const workerRunsOnGpu = () => (workerStep || selectedStep())?.device === 'webgpu';

/** How much of a conversation goes to the model at a time, and how many times at most. The newest part is always read. */
function summaryRoom() {
    if (ai.engine === 'gemini-nano') return { room: 12000, most: 3, points: 5 };

    return { room: localInputCap() - 200, most: 3, points: 5 };
}

function capText(text, cap, fromEnd = false) {
    const source = String(text || '');

    if (source.length <= cap) {
        return source;
    }

    return fromEnd ? source.slice(source.length - cap) : source.slice(0, cap);
}

/** Examples of what is wanted, as turns that were already taken. */
const turnsOf = (examples = []) => examples.flatMap((example) => [{ role: 'user', content: example.user }, { role: 'assistant', content: example.assistant }]);

function runLocal({ system, examples = [], user, fromEnd = false, maxTokens }, { onChunk, onDownloadProgress } = {}) {
    if (ai.modelState !== 'ready') {
        return Promise.reject(downloadRequiredError());
    }

    let target;

    try {
        target = ensureWorker();
    } catch (error) {
        return Promise.reject(error);
    }

    const requestId = ++requestSeq;
    const cap = localInputCap();

    if (workerStep) {
        beginAttempt(workerStep, 'generate');
    }

    return new Promise((resolve, reject) => {
        progressSink = onDownloadProgress || null;

        requests.set(requestId, {
            text: '',
            onChunk,
            resolve: (text) => {
                endAttempt();
                resolve(text);
            },
            reject: (error) => {
                endAttempt();
                reject(error);
            },
        });

        lastWorkerSignal = Date.now();
        armWatchdog();

        target.postMessage({
            type: 'generate',
            requestId,
            messages: [
                { role: 'system', content: system },
                ...turnsOf(examples),
                { role: 'user', content: capText(user, cap, fromEnd) },
            ],
            maxNewTokens: maxTokens || localMaxTokens(),
            maxChars: cap,
        });
    });
}

/* ------------------------------------------------------------------ */
/* Gemini Nano sessions                                                */
/* ------------------------------------------------------------------ */

function destroySession(session) {
    try {
        session?.destroy?.();
    } catch {
        /* already released */
    }
}

/** Each piece of the stream is what is new. */
async function readStream(stream, onChunk) {
    let latest = '';

    if (!stream) {
        return '';
    }

    if (typeof stream[Symbol.asyncIterator] === 'function') {
        for await (const chunk of stream) {
            const piece = typeof chunk === 'string' ? chunk : String(chunk?.content ?? chunk ?? '');
            latest += piece;
            onChunk?.(latest);
        }

        return latest;
    }

    if (typeof stream.getReader === 'function') {
        const reader = stream.getReader();
        const decoder = new TextDecoder();

        while (true) {
            const { done, value } = await reader.read();
            if (done) break;

            const piece = typeof value === 'string' ? value : decoder.decode(value, { stream: true });
            latest += piece;
            onChunk?.(latest);
        }

        return latest;
    }

    const text = String(stream);
    onChunk?.(text);

    return text;
}

async function streamSession(session, method, input, onChunk) {
    const streaming = session?.[`${method}Streaming`];

    if (typeof streaming === 'function') {
        return readStream(streaming.call(session, input), onChunk);
    }

    const call = session?.[method];

    if (typeof call !== 'function') {
        return '';
    }

    const result = String((await call.call(session, input)) || '');
    onChunk?.(result);

    return result;
}

/** One question to Chrome's own model. What it is told goes in `initialPrompts`: it does not read a `systemPrompt`. */
async function runNano({ system, examples, user }, hooks) {
    const promptApi = apiSurface('LanguageModel');

    if (!promptApi) {
        throw new Error('On-device drafting needs Chrome built-in AI or the offline model.');
    }

    let session = null;

    try {
        session = await promptApi.create({
            ...NANO_LANGUAGES,
            initialPrompts: [{ role: 'system', content: system }, ...turnsOf(examples)],
            monitor: nanoMonitor(hooks.onDownloadProgress),
        });

        return await streamSession(session, 'prompt', user, hooks.onChunk);
    } finally {
        destroySession(session);
    }
}

/* ------------------------------------------------------------------ */
/* Prompt shaping                                                      */
/* ------------------------------------------------------------------ */

function cleanOutput(text) {
    let value = String(text || '').trim();

    value = value.replace(/^```[a-z]*\s*/i, '').replace(/```$/, '').trim();

    if (value.length > 1) {
        const first = value[0];
        const last = value[value.length - 1];

        if ((first === '"' && last === '"') || (first === '“' && last === '”') || (first === '`' && last === '`')) {
            value = value.slice(1, -1).trim();
        }
    }

    return value;
}

/**
 * The small phone models often repeat lines of the system prompt after the answer
 * ("Keep the meaning. Never invent facts."), sometimes paraphrased. Remove every
 * instruction sentence that shows up verbatim, then any trailing sentences that read
 * like an instruction to the model.
 */
function stripEchoedInstructions(text, system) {
    let value = String(text || '');
    const sentences = String(system || '')
        .split(/(?<=[.!?])\s+/)
        .map((sentence) => sentence.trim())
        .filter((sentence) => sentence.length > 12);

    for (const sentence of sentences) {
        value = value.split(sentence).join('');
    }

    const instructionTail = /(?:^|(?<=[.!?\n]))\s*(?:Keep (?:about|roughly|the (?:same|meaning|existing|tone)|@mentions|it)|Never invent|Return (?:only|ONLY)|Preserve @mentions|Do not invent|Make it (?:shorter|longer)|Use (?:a [^.!?\n]*tone|only information)|Add a little more clarity)\b[^.!?\n]*[.!?]?\s*$/;

    for (let guard = 0; guard < 8 && instructionTail.test(value); guard += 1) {
        const next = value.replace(instructionTail, '');

        if (!next.trim()) {
            break;
        }

        value = next;
    }

    return value.replace(/[ \t]{2,}/g, ' ').replace(/\n{3,}/g, '\n\n').trim();
}

/** A model that writes nonsense here will do so every time: it is skipped from now on, as one that crashed is. */
function dropBrokenModel() {
    if (ai.engine === 'gemini-nano' || !workerStep) {
        return;
    }

    storageSet(LOCAL_BLOCKED_KEY, JSON.stringify([...new Set([...blockedSteps(), stepKey(workerStep)])]));
    stopWorker();
    invalidateReadyModel();
    ai.modelSizeHint = localModelHint();
}

/** Asks the model of this device once and gives its words as they are. */
async function askModel(instruction, hooks = {}) {
    if (ai.engine === UNAVAILABLE) {
        throw new Error('On-device AI is unavailable in this browser.');
    }

    ai.isGenerating = true;

    try {
        const answer = await (ai.engine === 'gemini-nano' ? runNano(instruction, hooks) : runLocal(instruction, hooks));

        if (isBroken(answer)) {
            dropBrokenModel();
            throw new Error('This AI model does not work on this device. Try again to set up another one.');
        }

        return answer;
    } finally {
        ai.isGenerating = false;
    }
}

async function executeTask({ instruction, tokens, hooks }) {
    const raw = await askModel(instruction, hooks);

    return restoreTokens(cleanOutput(ai.engine === 'gemini-nano' ? raw : stripEchoedInstructions(raw, instruction.system)), tokens || []);
}

/* ------------------------------------------------------------------ */
/* What a letter holds back: names, dates and amounts                  */
/* ------------------------------------------------------------------ */

function placeholder(index) {
    return `${TOKEN_PREFIX}${index}${TOKEN_SUFFIX}`;
}

/**
 * @param {string} text
 * @param {string[]} tokens
 */
export function restoreTokens(text, tokens) {
    let next = String(text || '');

    for (let index = 0; index < tokens.length; index += 1) {
        const needle = placeholder(index);
        next = next.split(needle).join(tokens[index]);
    }

    return next;
}

/* ------------------------------------------------------------------ */
/* Public tasks                                                        */
/* ------------------------------------------------------------------ */

/**
 * Rewrite what someone wrote. `names` are the people it may mention. A rewrite that lost a mention, a link or
 * a figure is asked for once more; what is missing even then goes to `onLost`, so the person can look. One that
 * is no rewrite at all, such as an answer to the message, is not given back.
 */
export async function rewriteDraftLocally(
    text,
    { tone = 'as-is', length = 'as-is', action = 'rewrite', names = [] } = {},
    { onChunk, onLost, onDownloadProgress } = {},
) {
    const source = String(text || '').trim();

    if (!source) {
        return '';
    }

    await initAiCapabilities();

    const kind = kindFor(source, rewriteKind({ action, tone, length }));
    const done = [];
    const lost = [];
    let edited = 0;
    let kept = 0;

    // The model sees marks where links and code are. `whole` puts them back into what it wrote.
    const { text: held, held: links } = holdLinks(source);
    const whole = (raw, piece) => mendMentions(cleanAnswer(raw), piece, names);

    for (const { lead, text: piece, gap, keep } of inPieces(held, kind)) {
        if (keep) {
            done.push(lead + piece + gap);
            continue;
        }

        const before = done.join('');
        const ask = async (missing, strict) => whole(await askModel({ ...rewritePrompt(piece, kind, missing, strict), maxTokens: rewriteTokens(piece) }, {
            onChunk: (chunk) => onChunk?.(putLinks(before + lead + whole(chunk, piece), links)),
            onDownloadProgress,
        }), piece);
        // Null is no rewrite at all, a list what is missing in it.
        const missingIn = (result) => (isNoRewrite(piece, result, kind) ? null : [...lostFrom(piece, result, names), ...(piece.match(/\[link \d+\]/g) || []).filter((mark) => !result.includes(mark))]);

        let result = await ask([], false);
        let missing = missingIn(result);
        if (missing === null || missing.length) {
            const second = await ask(missing || [], true);
            const still = missingIn(second);
            if (still !== null && (missing === null || still.length < missing.length)) [result, missing] = [second, still];
        }
        // What it cannot rewrite stays as it was written.
        if (missing === null) kept += 1;
        else edited += 1;
        done.push(lead + (missing === null ? piece : result) + gap);
        lost.push(...(missing || []));
    }

    if (kept && !edited) {
        throw new Error('The AI could not rewrite this without changing what it says. Your text is as it was.');
    }

    if (lost.length) onLost?.(lost.map((word) => putLinks(word, links)));

    return putLinks(done.join(''), links).trim();
}

/**
 * Ask the on-device model to choose one agent action. Returns the raw text;
 * `decideAgentPlan` parses it. The request and the channel catalog stay on device.
 */
export async function planAgentActionLocally(request, context, { onDownloadProgress } = {}) {
    const source = String(request || '').trim();

    if (!source) {
        return '';
    }

    await initAiCapabilities();

    return executeTask({
        instruction: agentPlanInstruction(source, context),
        tokens: [],
        hooks: { onDownloadProgress },
    });
}

/**
 * Write a message or a post from what someone asks for. `about` is what this device knows (aiFacts.js); only what
 * the request is about goes to the model. `messages` is the conversation it goes into, `current` a text to change.
 */
export async function writeDraftLocally(
    request,
    { tone = 'neutral', kind = 'message', about = {}, messages = [], current = '', reply = false, names = [] } = {},
    { onChunk, onDownloadProgress } = {},
) {
    const source = String(request || '').trim();

    if (!source) {
        return '';
    }

    await initAiCapabilities();

    const { text: held, held: links } = holdLinks([source, String(current || '').trim()].join('\n\u0000\n'));
    const [wish, there] = held.split('\u0000').map((part) => part.trim());
    // The smallest models write down whatever they are told, and give an example back as their answer.
    const small = ai.engine !== 'gemini-nano' && !workerRunsOnGpu();
    const facts = factsFor(source, small ? { leave: about.leave, holidays: about.holidays } : about);
    // A place to fill in is of no use in something that is sent as it is.
    const whole = (raw) => mendMentions(putLinks(cleanAnswer(raw.replace(/ ?\[(?!link \d)[^\]\n]{2,90}\]/gi, '')), links), `${source} ${current}`, names);
    const ask = async (never = []) => {
        const prompt = writePrompt(never.length ? `${wish} (Do not write ${never.map((word) => `"${word}"`).join(' or ')}: that is not so.)` : wish, { kind, tone, facts, messages, current: there, reply });

        return whole(await askModel({
            ...prompt,
            examples: small ? [] : prompt.examples,
            fromEnd: true,
            maxTokens: Math.max(localMaxTokens(kind === 'post' ? 'post' : 'write'), there ? rewriteTokens(there) : 0),
        }, { onChunk: (chunk) => onChunk?.(whole(chunk)), onDownloadProgress }));
    };
    const given = [source, current, ...facts, ...messages.map((message) => message.text)].join('\n');
    const wrongIn = (text) => [...inventedIn(text, given), ...claimsIn(text, given)];
    let text = await ask();
    let invented = wrongIn(text);

    if (invented.length) {
        text = await ask(invented);
        invented = wrongIn(text);
    }

    if (isTalk(text)) {
        if (reply) return 'Let me check and get back to you.';
        throw new Error('The AI on this device did not understand that. Say it in other words.');
    }

    // It does not know the answer and makes one up. This is what someone would say who has to look first.
    if (reply && invented.length && withoutSentences(text, invented) === text) {
        return 'Let me check and get back to you.';
    }

    return invented.length ? withoutSentences(text, invented) : text;
}

/**
 * Write or change the text of a letter on the device. `task` says what to do and `wish` what HR asks for.
 * Names, figures and {places} are held back, so a small model cannot bend them.
 * Recruitment writes with it too: `role` and `rules` then say what kind of text it is instead of a letter.
 */
export async function writeLetterLocally({ name, body, task, wish, keep = [], places = [], role = '', rules = '' }, { onDownloadProgress } = {}) {
    await initAiCapabilities();

    const tokens = [];
    const stash = (match) => {
        const known = tokens.indexOf(match);
        if (known >= 0) return placeholder(known);
        tokens.push(match);

        return placeholder(tokens.length - 1);
    };
    const escaped = keep.filter(Boolean).sort((a, b) => b.length - a.length).map((word) => word.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
    const guard = new RegExp([...escaped, '\\{[a-z_]+\\}', '\\p{N}{1,2} \\p{L}+ \\p{N}{4}', '[\\p{L}]*\\p{N}[\\p{L}\\p{N}]*(?:[.,/-]\\p{N}+)*'].join('|'), 'gu');
    const hold = (text) => String(text || '').replace(guard, stash);
    const system = [
        role || 'You write letters for the HR department of a company.',
        'Keep placeholders like __SMACK_TOKEN_0__ exactly as written: they stand for names, dates and amounts.',
        rules || 'Never invent a fact, a date or an amount. Where something is missing, write in [square brackets] what has to be added.',
        rules ? '' : 'Write plain text with an empty line between paragraphs. No subject line, no date, no signature.',
        places.length ? `Where the letter needs one of these details, write its place: ${places.map((place) => `{${place}}`).join(', ')}.` : '',
        role ? 'Return ONLY the finished text.' : 'Return ONLY the text of the letter.',
    ].filter(Boolean).join(' ');
    const user = [`${role ? 'What it is' : 'Kind of letter'}: ${name || 'letter'}`, `Task: ${task}`, wish ? `What it should say: ${hold(wish)}` : '', body?.trim() ? `Text:\n${hold(body)}` : ''].filter(Boolean).join('\n\n');

    return executeTask({
        instruction: { system, user, fromEnd: false, maxTokens: localMaxTokens('letter') },
        tokens,
        hooks: { onDownloadProgress },
    });
}

function messagePlain(message) {
    if (!message || message.deleted) {
        return '';
    }

    if (message.text && String(message.text).trim()) {
        return String(message.text).trim();
    }

    if (message.excerpt && String(message.excerpt).trim()) {
        return String(message.excerpt).trim();
    }

    return '';
}

/**
 * Summarize already-decrypted messages on the device, as a list of points. Nothing is uploaded. A long
 * conversation is read in parts. Only points that the conversation bears out are kept, and only those are shown
 * while it is still writing. When there is none, the messages that matter most are quoted instead. `when` gives the
 * time of a message in words; `onRead` says how many messages were read, of how many, and whether they are quoted.
 */
export async function summarizeMessagesLocally(
    messages,
    { when } = {},
    { onChunk, onRead, onDownloadProgress } = {},
) {
    await initAiCapabilities();

    const lines = transcriptLines(messages, when);

    if (!lines.length) {
        return '';
    }

    // The models that run without a graphics chip make things up when they sum up. There the messages speak for themselves.
    if (ai.engine !== 'gemini-nano' && !workerRunsOnGpu()) {
        const quoted = keyLines(lines);
        onRead?.({ messages: lines.length, of: lines.length, quoted: true });

        return asList(quoted.length ? quoted : lines.slice(-3));
    }

    const { room, most, points } = summaryRoom();
    const parts = transcriptParts(lines, room, most);

    onRead?.({ messages: parts.reduce((sum, part) => sum + part.split('\n').length, 0), of: lines.length, quoted: false });
    let found = [];

    for (const part of parts) {
        const together = (raw) => groundedPoints(asList([...found, ...groundedPoints(raw, part)]), parts.join('\n'));
        const raw = await askModel({
            ...summaryPrompt(ai.engine === 'gemini-nano' ? part : worthReading(part), { points: parts.length > 1 ? Math.max(2, points - 1) : points }),
            maxTokens: localMaxTokens('summarize'),
        }, {
            // Whole lines only: half a point cannot be held against what was said.
            onChunk: (chunk) => onChunk?.(asList(together(chunk.slice(0, chunk.lastIndexOf('\n') + 1)))),
            onDownloadProgress,
        });
        found = together(raw);
        onChunk?.(asList(found));
    }

    if (!found.length) {
        const read = parts.flatMap((part) => part.split('\n'));
        const quoted = keyLines(read);
        onRead?.({ messages: read.length, of: lines.length, quoted: true });

        return asList(quoted.length ? quoted : read.slice(-3));
    }

    // Chrome's own model leaves little out. The one that was downloaded is far smaller.
    return asList(ai.engine === 'gemini-nano' ? found : withLeftOut(found, keyLines(lines.slice(-parts.reduce((sum, part) => sum + part.split('\n').length, 0)))));
}

/* ------------------------------------------------------------------ */
/* Thread summary cache (localStorage, per device)                     */
/* ------------------------------------------------------------------ */

/**
 * Stable fingerprint for a thread transcript. Changes when replies are added,
 * edited, or deleted — used to invalidate the browser cache.
 * @param {Array<{ id?: string|number, deleted?: boolean, edited_at?: string, text?: string, document?: object, user?: { name?: string } }>} messages
 */
export function threadSummaryFingerprint(messages) {
    return (messages || [])
        .map((message) => {
            const body = messagePlain(message);

            return [
                message?.id ?? '',
                message?.deleted ? '1' : '0',
                message?.edited_at || '',
                message?.user?.name || '',
                body,
            ].join('\u001f');
        })
        .join('\n');
}

function threadSummaryStorageKey(workspaceSlug, threadRef) {
    return `${THREAD_SUMMARY_CACHE_PREFIX}${workspaceSlug}.${threadRef}`;
}

/**
 * @returns {{ text: string, fingerprint: string, savedAt: number } | null}
 */
export function readCachedThreadSummary(workspaceSlug, threadRef) {
    if (!workspaceSlug || !threadRef) {
        return null;
    }

    try {
        const raw = localStorage.getItem(threadSummaryStorageKey(workspaceSlug, threadRef));

        if (!raw) {
            return null;
        }

        const parsed = JSON.parse(raw);

        if (!parsed?.text || !parsed?.fingerprint) {
            return null;
        }

        return {
            text: String(parsed.text),
            fingerprint: String(parsed.fingerprint),
            savedAt: Number(parsed.savedAt) || 0,
        };
    } catch {
        return null;
    }
}

export function writeCachedThreadSummary(workspaceSlug, threadRef, text, fingerprint) {
    if (!workspaceSlug || !threadRef || !text || !fingerprint) {
        return;
    }

    try {
        localStorage.setItem(
            threadSummaryStorageKey(workspaceSlug, threadRef),
            JSON.stringify({
                text: String(text),
                fingerprint: String(fingerprint),
                savedAt: Date.now(),
            }),
        );
    } catch {
        /* storage can be full or blocked */
    }
}

export function clearCachedThreadSummary(workspaceSlug, threadRef) {
    if (!workspaceSlug || !threadRef) {
        return;
    }

    try {
        localStorage.removeItem(threadSummaryStorageKey(workspaceSlug, threadRef));
    } catch {
        /* ignore */
    }
}
