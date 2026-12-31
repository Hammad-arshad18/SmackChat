# Frontend (`resources/js/`)

Vue 3 SPA with Pinia, PrimeVue, and a TipTap composer. Laravel serves one Blade view and the router takes over. `@` is an alias for `resources/js`.

## Where things live

- `router.js`: every page. Workspace pages are children of `Shell.vue` under `/w/:slug`.
- `api.js`: the axios instance (`/api`, cookies on). Use it for every request, and `errorText(error)` for the message shown to the person.
- `stores/auth.js`: the signed-in user. `stores/office.js`: workspace, channels, unread, shift, and the realtime bindings. Show or hide a control with `office.can('attendance.view')`, not the role; the keys are in `lib/permissions.js`, and the owner gives them on `views/AccessView.vue`. `stores/calls.js`: huddles and WebRTC. `stores/ui.js`: theme, density, reduced motion, sound and notification preferences, and whether the command palette is open.
- `realtime.js`: the Ably client. `bindOffice` is called by the office store; views do not subscribe on their own.
- `e2e.js`: device key, channel keys, seal, reveal, search.
- `time.js`: all date, duration, and money formatting. Reuse it instead of formatting inline.
- `lib/heic.js`: a HEIC photo of an iPhone becomes a JPEG here before it is used. A new file chooser, drop zone or paste handler passes its files through `withoutHeic` or `withoutHeicToast` first and adds `HEIC_ACCEPT` to `accept`.
- Form fields are PrimeVue components, registered in `app.js`. A date or time is `components/DateField.vue` (`YYYY-MM-DD`, or `HH:mm` with `time`), never `type="date"`.
- `views/ChannelView.vue` (with `components/chat/`) and `components/Composer.vue` (with `components/composer/`) are the two largest files. Read the part you need rather than the whole file.
- `vendor/liquid-glass/` is third-party code. Its `lg-` tags are registered as custom elements in `vite.config.js`. Do not edit it.

## Messages in the browser

- Send with `sealDocument(office, channel, document)` and post the result as `sealed`. Never post a plaintext `document`.
- A message from the API or Ably is unreadable until `revealMessage(office, message)` has run on it. Any new place that shows message text must reveal first.
- Search uses `searchMessages` in `e2e.js`: the server returns recent rows and the filter runs here. The search phrase must not go into a request.
- Drafts stay in `localStorage` under `smack.draft.`, unsent messages under `smack.outbox.`. The device key is in `localStorage` (`smackchat.e2e.v1.{userId}`) and the unlocked master key in `sessionStorage` (`smackchat.e2e.master.v1.{userId}`). Do not log them or send them anywhere.

## Polls

- `lib/ballot.js` has everything that can be tested without a browser: what is sealed, how a choice is counted, and what a broadcast may change (`keepMine`). `polls.js` is the requests, `PollCard.vue` the card, `PollComposer.vue` the dialog.
- The card is shown when `ballotOf(message)` finds both `message.poll` and the opened `document.poll`. `lib/poll.js` is something else: repeated requests.

## URLs

- Use `message.ref` and `message.parent_ref` for `thread`, `m`, and `reply` query values. Numeric ids stay in memory only.
- `?thread=` must survive a refresh, and closing the thread removes it.
- `?call={id}` joins once and is then removed from the URL.

## Calls

- `CallDock.vue` is the whole call UI: the dock (voice card, dark video stage, minimized, full screen) and the incoming ring. Its styles are one block in `app.css` driven by the `--call-*` variables.
- The incoming screen (`.call-ring`) is a full phone-style screen under 640px and a dark corner banner above it. Its buttons are plain `<button>`s, not PrimeVue ones.
- `lib/ringtone.js` draws each ringtone into a buffer and loops it. Add a tone to `TONES` and `RINGTONES` together; Settings lists `RINGTONES`.
- Sound comes from `CallAudio.vue` and `calls.remoteAudio`. Video tiles are muted. Do not route a voice through a `<video>`.
- With two people the other person fills the stage and the self view sits in a corner (`duo`); tapping the small tile swaps them. Pins show from three people up.

## Realtime

- Assume Ably may be absent. Anything that reacts to a live event also needs a polling path that reaches the same state: `ChannelView.vue` polls the open conversation, `stores/office.js` polls channels, people and the shift, `stores/calls.js` polls active calls and signals. All of it goes through `createPoll` (`lib/poll.js`): slow while Ably is connected, stopped or slow in a hidden tab, and slower after every failure. The tests of everything in `lib/`: `node --test resources/js/lib/*.test.js`. A tested file has no `@/` imports, so it runs without a browser.
- On `message.reacted`, keep the viewer's own `mine` flag unless `actor_id` is the viewer.

## Layout

- The styles of a page that is not in V2 yet are in `resources/css/app.css`. Find the existing block for a component and extend it; match the tokens already used there. A V2 component has its own `<style scoped>`: see "V2 redesign".
- A `display: grid` without columns grows to fit its widest child. Give one that holds chips, names or previews `grid-template-columns: minmax(0, 1fr)`, or it runs out of its dialog, drawer or sidebar.
- The sidebar (`WorkspaceNav.vue`, with its parts in `components/frame/`): the menu (`NavMenu.vue`) is inside `.nav-scroll` with the conversations (`NavConversations.vue`). Do not take it out: a fixed menu left them no room on a low screen. A new page goes into `links` of `NavMenu.vue` with a `key` of its own (letters only) and is folded under More; `front: true` is for the few that everyone opens every day. Its name in the top bar is in `lib/frame.js`. People arrange it themselves (`MenuOrder.vue`, `lib/menu.js`), so never rename a key. A folded page shows itself while it is open or has a count. Check it at a height of 735px.
- Under `max-width: 1080px` the thread is a full-screen sheet and the channel composer is hidden. Check both widths after any chat layout change, and a tap and a pull on a message with a touch screen (the mobile preset of the browser pane has one).
- The document never scrolls: `.app-shell` is the screen, and each page scrolls inside it. A new scroll area gets `position: relative`, or `.sr-only` labels and the inputs of switches inside it are laid out against the document. Check a new page with enough in it to scroll: `document.scrollingElement.scrollHeight` must equal `innerHeight`. `tests/Unit/AppFrameTest.php` guards the frame.
- Light, dark, and system themes all need to work. `theme.js` holds the PrimeVue preset.

## V2 redesign

The app is being redesigned one part at a time, on PrimeVue, with Motion for Vue (`motion-v`) and Vue Bits. Both looks live side by side until the last part. The look of a page that people use every day is not changed without showing it first: the frame (sidebar, top bar) keeps its old look, and what is inside the pages is redesigned in the colours the app has. Only the sign-in page has the V2 colours.

- A page is in V2 when its route has `meta: { v2: true }`. The router then calls `ui.applySkin`, which puts `v2` on `<html>`, and `resources/css/v2/tokens.css` gives the colour variables of `app.css` their V2 values under the same names. So PrimeVue and the shared classes follow, and a page without the flag looks as before. Never style against `html.v2` in a component: use the variables.
- The scales are new names and exist everywhere: `--gap-1` to `--gap-8`, `--type-xs` to `--type-3xl`, `--motion-fast|base|slow`, `--curve-out`, `--curve-in-out`, and `--now` (amber, only for "now": the hand of a clock, today in a calendar).
- A V2 page is built from components, and a V2 component keeps its styles in `<style scoped>`, written with the variables. Nothing new goes into `app.css`. When a page moves to V2, its old block in `app.css` is deleted in the same change, unless another page still uses it.
- `components/frame/` is the sidebar and the top bar. The skeleton they sit in (`.app-shell`, `.app-sidebar`, `.app-main`, `.app-stage`) stays in `app.css`, where `AppFrameTest` reads it.
- `components/ui/` is what pages are made of. `UiPageHead`, `UiStats`, `UiStat` and `UiEmpty` draw the shared classes of `app.css` (`page-head`, `stat-strip`, `empty-mini`), which many pages still write by hand: use the component in new code and when a page is touched, and change the look in `app.css`, so that both stay alike. `UiPanel` and `UiReveal` have their own styles. Add to it when a second page needs the same thing, not before. `components/bits/` is Vue Bits, copied in: read its README. A folder like `components/auth/` is the parts of one page.
- The small pieces that move are ours, made after the micro components of Vue Bits, with our colours and icons (Vue Bits brings Tailwind classes and a second icon set): `UiSegment` (every tab row and either-or; there is no `SelectButton` any more), `UiPick` (a filter as a chip, for a short fixed list; a list of people stays a `Select`), `UiCount` (digits that roll; `UiStat` uses it), `UiCheck`, `UiRing` (how far something is, until it is a tick), `UiTank` (what is left), `UiStepper` (month, year), `UiSaveBar` (comes up when something on a page was changed), `UiFaces`. Each says in its head what it is for.
- PrimeVue adds its styles to the page after `app.css`. A rule there with the same weight as one of its own loses, so write a class more (`.p-tag.p-component`).
- In a scoped style, write a class of `<html>` plainly: `.app-dark .thing`, `.reduce-motion .thing`, `:root[data-density="compact"] .thing`. Never `:global(.app-dark) .thing`: Vue makes the whole rule global, and it becomes a rule for `<html>` itself. And a rule in `app.css` loses to a scoped one of the same weight, so a card that a view styles (`.bento-card`) cannot get its ground from a global class any more.
- State: what several components or pages share is in a Pinia store. What a form holds while it is open is a composable beside the stores (`signIn.js`, like `refresh.js`), and what can be tested without a browser is in `lib/`.
- Movement: the figures are in `lib/motion.js` and nowhere else. `<MotionConfig>` in `App.vue` follows `ui.motionMode`, so Motion stops moving things for whoever turned on "Reduce motion" or whose device asks for it. Anything else that moves by itself (a canvas, a loop, a Vue Bits component) asks `ui.still` and is not mounted while it is true. One arrival for a page, not one for each block.
- Check a V2 page in light and dark, at a desktop width, at 1024px and on a phone, and once with "Reduce motion" on.

The parts, in order. Tick one off here when it is done:

1. Done: the foundation (tokens, motion, `components/ui`, Vue Bits) and the sign-in page (`AuthView`, `components/auth/`).
2. Done: the frame, as components and in the look it had. The sidebar and the top bar are `components/frame/` (`TopBar`, `NavMenu`, `NavConversations`, `WorkspaceSwitch`, `NavAccount`) with the rules they had in `app.css`, word for word, in their own scoped styles. A V2 look for the frame (flush to the edges, porcelain, no breadcrumb) was built and turned down on 2026-12-31: the floating panels, the warm paper, the lime of the open page and the breadcrumb stay. New are only the mark that slides to the open page and that a page fades in when the path changes (`isAnotherPage`), by its opacity alone. The route of `Shell.vue` has no `v2`. Still to split: the dialogs of `Shell.vue`.
3. Done, for what pages share: the pieces every page is made of were redesigned where they are defined, so all pages changed together. In `app.css`: tables (`.p-datatable`: a quiet line of labels, no band, sort arrows on hover), tabs and view switches (`UiSegment` since part 4), tags, the focus ring of fields, the page head (`.eyebrow` in ordinary letters, a smaller `.display-title`), panels (a line, no shadow, 18px), `.card-kicker`, empty states, and the figures (`.stat-strip` is one band divided by lines, two to a row on a phone). In `theme.js`: controls are 10px and lower. As components: `UiPageHead`, `UiStats` with `UiStat`, `UiEmpty`, used on People, Attendance and Leave so far. Today is `LoungeView` with its cards in `components/today/` (`TodayPulse`, `TodayInbox`, `TodayWeek`, `TodayNext`, `TodayLeave`): the view works the figures out and passes them in, the cards only draw. The clock card is still `ShiftWidget`, with `components/ui/DayDial.vue` where the percentage knob was: the hours of the office as an arc, what was worked filled in, each punch a mark, all by the company's clock (`dayOf`, `minutesInZone` in `lib/dayDial.js`). A person on People is `components/people/PersonCard.vue`. A row that leads somewhere (`.asset-line`, in 18 files) lights up and shows an arrow; a row about a date can start with `UiDateLeaf`, as the leave requests do.
4. Done: chat. `ChannelView` keeps the logic and puts the page together from `components/chat/`: `ChatHeader` (its name and its faces open the details), `MessageFrame` (what every message stands in, sent or not; `MessageRow` and `PendingMessage` fill it, and a reply in a thread is a `MessageRow` with `reply`), `MessageTools`, `MessageReactions`, `ThreadPanel`, `SummaryCard` (both AI summaries), `ChannelDetails`, `ConversationSearch`. The tools of a message float beside it and take no room: with a mouse on hover, from the keyboard on focus, on a touch screen after a tap on the message (`toolsOf`), and a pull to the right answers in a thread (`lib/pull.js`). What is not needed often is in one menu of the page (`moreItems`), by its name: put a new action there, not as an icon on every message. The composer is one field with its tools in a row under it (`components/composer/`: `FormatBar` folds away behind Aa, `SendButton`); one AI button asks what to write while the field is empty and changes what is there otherwise. `.mine` is also the class of a whole message: a part inside one never styles a bare `.mine`. `MediaPreview` was made for this look already and is unchanged.
5. Done: people and time. Time is drawn, not only written, and always the same way: evergreen is worked, lime is overtime, amber (`--now`) is now, citrus is leave. `components/attendance/`: `HourCalendar` (days that fill with hours up to the line of a full day), `FloorLine` (everyone of today on one line of hours, also on Schedule), `TeamBoard`, `DayStrip` (in and out in the ledger), `WeekWindow` (the working week: a press opens or closes a day). `components/leave/`: `LeaveTanks`, `AwayLine`. `components/employees/`: `EmployeeHead`, `SectionNav` (tabs that follow the scrolling). HR has its lines of time left in `HrExpiries` and its ticks in `DepartureView`. Where things stand on a line is worked out in `lib/floor.js` (hours of a day) and `lib/ahead.js` (days ahead), which are tested.
6. Money and things: Payroll, Assets, Supplies, Approvals.
7. Feed, Recruitment and Tock.
8. Settings, Billing, the invite, offer and landing pages, dialogs, and then the cleanup: the V2 values move to `:root`, the `v2` class and what is left of the old styles go.

## On-device AI

`ai.js` runs rewrite, draft, and summarize on the device: Chrome's built-in model first, then the Transformers.js worker in `workers/ai.worker.js`. `agent.js` turns an Ask AI request into up to three of those tasks, or into search, open, unread, or a clock punch. A draft or reply is sent, and a punch runs immediately. No text of this AI goes to the API. Keep it that way.

## Payroll

`views/PayrollView.vue` has the tabs (`components/payroll/`), `views/PayrollRunView.vue` one payroll. Amounts are whole numbers: enter them with `MoneyField.vue` and show them with `payMoney` from `lib/payroll.js`. The page does not calculate pay; it shows the lines the server made. `PayPerson.vue` is one person's pay, in Payroll and on their page under People (`#pay`): change it there once. `smack-payroll` on `window` says that something changed.

## Assets

`views/AssetsView.vue` has the tabs (`components/assets/`), `AssetView.vue` one asset, `GatePassView.vue` one gate pass. The words are in `lib/assets.js`. Each control asks for its own permission (`office.can('assets.assign')`), and prices are neither shown nor sent without `assets.prices`. A page loads through `useAssetRefresh` (`assets.js`), which looks again on `smack-assets` and polls slowly. After a change of your own, call `office.refreshMembers()`: the count in the menu comes with it. Text that offers earlier entries is `SuggestField.vue`, not an editable `Select`, whose list covers the next field.

## Approvals and the bell

`views/ApprovalsView.vue` lists every kind with the words of `lib/approvals.js` and opens the dialog of that kind (`LeaveDecisionDialog`, `employees/DocumentDecisionDialog`, `PayRequestDialog`, `SupplyDecisionDialog`, `SupplyMoneyDialog`); a payroll opens its own page. `stores/notices.js` has what the person was told: `receive` for a live one, `sync` with what `GET /members` says. Both raise `smack-notice` on `window`, and `Shell.vue` says it.

## Supplies

`views/SuppliesView.vue` is the lists, `SupplyRequestView.vue` one request, `components/supplies/SupplyForm.vue` asking. What the viewer may do comes from the server in `request.can`. Times on a signature are shown with `stampTime`, by the clock of the company, so that they match the printed form.

A page that reloads on a live event uses `useRefresh(events, load)` from `refresh.js`; `useAssetRefresh` is that for assets. A `MoneyField` or `InputNumber` says what was typed when it is left, so do not disable the submit button until it has a value: the first press would do nothing.

## Recruitment

`views/RecruitmentView.vue` has the tabs (`components/recruitment/`: `OpeningList`, `CandidatePool`, `InterviewList`), `JobOpeningView.vue` one opening with its candidates stage by stage, `CandidateView.vue` one candidate with an `ApplicationCard` for each opening. The words, the proposed emails and what is read out of a CV are in `lib/recruitment.js`, which is tested; `lib/cv.js` reads the text of a PDF on the device. What the viewer may do comes from the server in `can`, and an offer amount is neither shown nor sent without `can.amounts`. A page loads through `useRecruitmentRefresh` (`recruitment.js`), which looks again on `smack-recruitment`. `OfferDialog.vue` saves an offer and, with the switch on, emails it: what it shows under the message (the table, the buttons, the letter) is what goes out. `RecruitAi.vue` is the AI under a text field (what a job is, what it asks for, the message of an email): closed it is one small button, open it is the panel of the feed's AI, and what it writes can be taken back. `views/OfferView.vue` is where the candidate answers, without an account. An interview's time is typed and shown by the clock of the company (`companyClock`, `interviewTime`), not of the device.

## Feed

`views/FeedView.vue` is the page, `components/feed/` its parts: `PostBox` makes a post, `FeedEditor` is where its words are written (TipTap, with `FeedAi` for the wording), `PostCard` shows one, `PostFiles` and `FeedPicture` its pictures and documents, `PostComments` what is written under it, `MentionField` and `FeedText` the words. `stores/feed.js` keeps the posts while the person is elsewhere and asks only for what changed; `lib/feed.js` has what can be tested without a browser (where a changed post goes, the picture grid, mentions). `feedFiles.js` gets pictures, from the bucket into a cache or from this server, and `pictures.js` makes a picture smaller and its small copy before it is uploaded. New posts of others wait behind a button unless the person is at the top. A post opened by a link (`?post=`) is `feed.linked`, apart from the list: do not put an older post into `posts` while there is more to load (`holds`). The look is its own: no page title, the dark box where a post is made, pictures to the edge of their card, and beside the posts on a wide screen what `feedDigest` finds in them. `smack-feed` on `window` says that something changed; nothing on that event may ask for the people of the workspace.

## HR management

`views/HrView.vue` has the tabs (`components/hr/`), and `office.hrTabs` says which of them someone has: the menu, the router guard and the page all ask it. `office.hr('letters')` says whether the company uses a part. `LetterWrite.vue` writes a new letter and answers a request, also on the Approvals page. `components/FeatureSettings.vue` has the switches of all modules, `HrSettings.vue` how the parts of HR work. `HrOverview.vue` is the dashboard: the marks of today are full, half or empty as well as coloured, so that colour is never the only sign. `LetterAi.vue` is the AI for letters and templates, and starts with the prompt of the template. `LetterEditor.vue` is the only field for the text of a letter: a gap in it is a node, never a bracket. The page beside it is the real PDF.

## Assistant

The company's chatbot is separate from the above and does go to an outside provider. Never send it anything from the composer, a draft or a chat.

- `stores/assistant.js` holds the open conversation and reads the answer with `fetch`, because axios cannot read a stream. The answer goes on while the person is on another page.
- `assistantActions.js` carries out a confirmed suggestion, always with the `input` the server returned from `confirm`. A type without a runner does nothing.
- `AssistantText.vue` is the only thing that shows a model's words.

## Service worker

`public/sw.js` handles push and notification clicks. A change there only reaches people after the worker updates, so test with a hard reload and an unregistered worker.
