/** Calls `onEvent` for each line of JSON in a response, as soon as the line is whole. */
export async function readJsonLines(body, onEvent) {
    const reader = body.getReader();
    const decoder = new TextDecoder();
    let buffer = '';

    for (;;) {
        const { value, done } = await reader.read();
        buffer += done ? decoder.decode() : decoder.decode(value, { stream: true });
        const lines = buffer.split('\n');
        buffer = done ? '' : lines.pop();
        for (const line of lines) {
            if (line.trim()) onEvent(JSON.parse(line));
        }
        if (done) return;
    }
}
