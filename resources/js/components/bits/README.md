# Vue Bits

Animated components from [Vue Bits](https://vue-bits.dev), copied in as their registry has them.
Copyright (c) 2025 David Haz, MIT + Commons Clause: they may be used inside SmackChat, and may not be
sold, sublicensed or redistributed as components.

| Component | Where |
| --- | --- |
| `Silk` | `ui/UiLight.vue`: the folds of light on pine (the running shift, sign-in, the front page) |
| `Counter` | `ui/UiRoll.vue`: the hours of the shift, digit by digit |
| `Orb` | `AssistantChat.vue`: Tock before the first question |
| `GradualBlur` | `ChannelView.vue`: messages go out of focus at the field |

- Add one with `node scripts/add-vue-bit.mjs Name`. It prints the packages the component needs.
- Tailwind is not run here: take one that brings its own `<style>`.
- Do not edit a file in this folder: adding it again would undo the edit. Wrap it instead.
- A bit that moves by itself is shown only while `ui.still` is false (`stores/ui.js`), and it rests when
  nobody is looking (`UiLight`): people have this app open all day, on a battery.
