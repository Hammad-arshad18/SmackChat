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
- `views/ChannelView.vue` and `components/Composer.vue` are the two largest files. Read the part you need rather than the whole file.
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

- All styles are in `resources/css/app.css`. Find the existing block for a component and extend it; match the tokens already used there.
- A `display: grid` without columns grows to fit its widest child. Give one that holds chips, names or previews `grid-template-columns: minmax(0, 1fr)`, or it runs out of its dialog, drawer or sidebar.
- The sidebar (`WorkspaceNav.vue`): the menu is inside `.nav-scroll` with the conversations. Do not take it out: a fixed menu left them no room on a low screen. A new page needs a `key` of its own (letters only) and is folded under More; `front: true` is for the few that everyone opens every day. People arrange it themselves (`MenuOrder.vue`, `lib/menu.js`), so never rename a key. A folded page shows itself while it is open or has a count. Check it at a height of 735px.
- Under `max-width: 1080px` the thread is a full-screen sheet and the channel composer is hidden. Check both widths after any chat layout change.
- The document never scrolls: `.app-shell` is the screen, and each page scrolls inside it. A new scroll area gets `position: relative`, or `.sr-only` labels and the inputs of switches inside it are laid out against the document. Check a new page with enough in it to scroll: `document.scrollingElement.scrollHeight` must equal `innerHeight`. `tests/Unit/AppFrameTest.php` guards the frame.
- Light, dark, and system themes all need to work. `theme.js` holds the PrimeVue preset.

## On-device AI

`ai.js` runs rewrite, draft, and summarize on the device: Chrome's built-in model first, then the Transformers.js worker in `workers/ai.worker.js`. `agent.js` turns an Ask AI request into up to three of those tasks, or into search, open, unread, or a clock punch. A draft or reply is sent, and a punch runs immediately. No text of this AI goes to the API. Keep it that way.

- What a model is asked and what is made of its answer is `lib/aiText.js`, which is tested. The models are small: short instructions, examples of the very case, and a check afterwards. A new task gets all three. The people in the examples have names no company has (`EXAMPLE_NAMES`), so one that turns up in an answer is noticed.
- Chrome's model is told what to do in `initialPrompts`. It ignores a `systemPrompt` without a word, and then answers the text instead of rewriting it.
- A rewrite goes line by line (`inPieces`), so a list stays a list, and is held against the original: a lost figure, link or mention is asked for once more and then named (`onLost`). A question stays a question. Text goes in with `documentText` and comes back with `textToDocument`.
- The posts of `#timesheets` are the server's own words (`AttendanceService::postTimesheet`), and `lib/timesheet.js` reads them back into figures without a model. Change the words, what reads them and both tests together.
- A summary keeps only points the conversation bears out (`groundedPoints`), and with a downloaded model what it left out is quoted under them. Models that run without a graphics chip do not summarize: the messages that matter are quoted (`keyLines`), and the card says so.
- What a message may need to know comes from `aiFacts.js`, and `factsFor` picks only what the request is about. Never a reason of leave, and never leave that was not approved.
- To try a model, let a real browser run it: how it does in another runtime says nothing about WebGPU.

## The file viewer

`MediaPreview.vue` opens every file. A PDF (`components/viewer/PdfView.vue`) and the photo of a private paper (`PictureView.vue`) have `ViewerTools`; a new kind of file gets a view of its own there, and its tools only when `handled` says so. Close a PDF with `closePdf`: they share one worker, which opens nothing new until that is done.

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
