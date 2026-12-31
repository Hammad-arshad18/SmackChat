# Vue Bits

Animated components from [Vue Bits](https://vue-bits.dev), copied in as their registry has them.
Copyright (c) 2025 David Haz, MIT + Commons Clause: they may be used inside SmackChat, and may not be
sold, sublicensed or redistributed as components.

- Add one with `node scripts/add-vue-bit.mjs Name`. It prints the packages the component needs and
  the Tailwind classes of its template.
- Tailwind is not run here. Write what those classes do into `resources/css/v2/bits.css`, under the
  component's own class.
- Do not edit a file in this folder: adding it again would undo the edit. Wrap it instead.
- A bit that moves by itself is shown only while `ui.still` is false (`stores/ui.js`).
