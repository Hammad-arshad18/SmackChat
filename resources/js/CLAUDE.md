# Frontend (`resources/js/`)

Vue 3 SPA with Pinia, PrimeVue, and a TipTap composer. Laravel serves one Blade view and the router takes over. `@` is an alias for `resources/js`.

## Where things live

- `router.js`: every page. Workspace pages are children of `Shell.vue` under `/w/:slug`.
- `api.js`: the axios instance (`/api`, cookies on). Use it for every request, and `errorText(error)` for the message shown to the person.
- `stores/auth.js`: the signed-in user. `stores/office.js`: workspace, channels, unread, shift, and the realtime bindings. Show or hide a control with `office.can('attendance.view')`, not the role; the keys are in `lib/permissions.js`, and the owner gives them on `views/AccessView.vue`. `stores/calls.js`: huddles and WebRTC. `stores/ui.js`: theme, colour, background, density, reduced motion, sound and notification preferences, and whether the command palette is open.
- `realtime.js`: the Ably client. `bindOffice` is called by the office store; views do not subscribe on their own.
- `e2e.js`: device key, channel keys, seal, reveal, search.
- `time.js`: all date, duration, and money formatting. Reuse it instead of formatting inline.
- `lib/sealed.js`: files in a company's bucket are encrypted. A file that the browser sends there itself is encrypted here first, with the key that came with the upload link (`sendFile` in `lib/uploads.js` does it), and one it loads from there is opened here with the key that came with the download link (`lib/attachments.js`, `feedFiles.js`). It is the same format as `App\Support\FileCipher`. A file that goes through this server needs none of it.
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

## Forwarding

- `lib/forward.js` has what can be tested without a browser: the document of a forward, reading one back, and who it can go to. `forward.js` copies the files and sends, `ForwardDialog.vue` is the dialog, `ForwardCard.vue` what is shown, sent or not. A new place that draws a message asks `forwardOf(document)` before `MessageBody`.

## URLs

- Use `message.ref` and `message.parent_ref` for `thread`, `m`, and `reply` query values. Numeric ids stay in memory only.
- `?thread=` must survive a refresh, and closing the thread removes it.
- `?call={id}` joins once and is then removed from the URL.

## Calls

- `CallDock.vue` is a call that is going on: voice card, video stage, minimized, full screen. Its styles are in the component, driven by its `--call-*` variables.
- `CallRing.vue` is the incoming screen: a full phone-style screen under 640px and a corner banner above it. It follows the theme. Its buttons are plain `<button>`s, not PrimeVue ones.
- `lib/ringtone.js` draws each ringtone into a buffer and loops it. Add a tone to `TONES` and `RINGTONES` together; Settings lists `RINGTONES`.
- Sound comes from `CallAudio.vue` and `calls.remoteAudio`. Video tiles are muted. Do not route a voice through a `<video>`.
- With two people the other person fills the stage and the self view sits in a corner (`duo`); tapping the small tile swaps them. Pins show from three people up.

## Realtime

- Assume Ably may be absent. Anything that reacts to a live event also needs a polling path that reaches the same state: `ChannelView.vue` polls the open conversation, `stores/office.js` polls channels, people and the shift, `stores/calls.js` polls active calls and signals. All of it goes through `createPoll` (`lib/poll.js`): slow while Ably is connected, stopped or slow in a hidden tab, and slower after every failure. The tests of everything in `lib/`: `node --test resources/js/lib/*.test.js`. A tested file has no `@/` imports, so it runs without a browser.
- On `message.reacted`, keep the viewer's own `mine` flag unless `actor_id` is the viewer.

## Layout

- The document never scrolls: `.app-shell` (in `resources/css/app.css`) is the screen, and each page scrolls inside it. A new scroll area gets `position: relative`, or `.sr-only` labels and the inputs of switches inside it are laid out against the document. Check a new page with enough in it to scroll: `document.scrollingElement.scrollHeight` must equal `innerHeight`. `tests/Unit/AppFrameTest.php` guards the frame.
- A `display: grid` without columns grows to fit its widest child. Give one that holds chips, names or previews `grid-template-columns: minmax(0, 1fr)`.
- The sidebar (`WorkspaceNav.vue`, parts in `components/frame/`) is: the company, search, the pages above the conversations, channels, direct messages, the pages under "Workplace", the person. The middle scrolls together in `.nav-scroll`. The pages are in `navPages.js`: a new one goes into `links` with a `key` of its own (letters only); `front: true` puts it above the conversations. Its name in the top bar is in `lib/frame.js`. People arrange the pages themselves (`MenuOrder.vue`, `lib/menu.js`), so never rename a key. A folded part still shows what is open or has a count. Check it at a height of 735px.
- Under `max-width: 1080px` the sidebar is a drawer, the thread and a side panel cover the screen, and the channel composer is hidden while a thread is open. Check both widths after any chat layout change, and a tap and a pull on a message with a touch screen (the mobile preset of the browser pane has one).
- Light, dark and system themes all need to work, in another colour than evergreen too, and with "Reduce motion".

## The design (V2)

White sheets that float on a softly lit ground, one accent, which is evergreen until someone chooses another, one typeface (Geist, packaged), dense tables, and a record that opens as a sheet beside its list. No slogans and no cartoons.

- **Ticks:** an amount of time is drawn as ticks, never as a plain bar: `UiTicks` (an amount of a whole), `today/DayRuler.vue` (a day), `lib/ticks.js`. In a table a bar is cut into ticks with a `mask` (`MonthTable.vue`, `LeaveBalances.vue`: a day of leave has the same width in every row).
- **Pine:** the person's own running shift, the sign-in pane, the head of the welcome and the front page stand on `--pine`, dark in both themes, with `--lumen` for what is lit. Nothing else does, but the pop-ups. Its buttons are `.punch`. The shift is on Today (`TodayShift.vue`) and in the top bar of every other page (`ShiftIsland.vue`).
- **Colour themes:** `tokens.css` is written in evergreen. `lib/palette.js` turns its colours to another hue with the same luminance, and `colorTheme.js` puts them in one style sheet after ours. So write a colour only in `tokens.css`, as `#rrggbb` or `rgba()`, never in a component; what says a state (warn, danger, success, faces, leave) is in `FIXED` there. A canvas reads colours with `useTokens`. The choice is `ui.palette`, `ui.hue` and `ui.ground`, on this device (`ThemePicker.vue`, in Settings and in `ThemeDialog.vue`). A new pair of words and ground goes into `palette.test.js`, which holds all hues to 4.5.
- **Tiles:** figures (`UiStats`), days of the calendar and cards inside a sheet are tinted tiles without a line. A table has a tinted head and rows that light up with round corners.
- **Sheets:** `.app-stage` in `app.css` makes the root of a page a sheet; in `.split` and `.chat` each pane is one. `.page.loose` has no sheet, and its `UiPanel`s are the sheets.
- **Vue Bits** (`components/bits/`, see its README) are wrapped, not used directly: `UiLight` (Silk), `UiRoll` (Counter), the Orb in `AssistantChat.vue`, GradualBlur over the field of a chat. A canvas rests when nobody is looking and is not there at all with "Reduce motion".

**Where the look is**
- `resources/css/tokens.css` has every colour, size and corner, for light and dark under the same names. Never write a colour in a component, and never ask which theme is on: add a name with both values. `theme.js` gives PrimeVue the same names; `prime.css` is what a token cannot say.
- `icons.css` is the icon set: 16px line icons with a 1.5 stroke under PrimeVue's class names (`pi pi-search`). There is no icon font.
- `ui.css` and `forms.css` are what pages share, `pages/*.css` what one area needs. A component's own look is in its `<style scoped>`. PrimeVue adds its styles after ours: write a class more (`.p-tag.p-component`). In a scoped style write a class of `<html>` plainly, never `:global(.app-dark) .thing`.

**Type and size:** 13.5px text, 14.5px messages, 15.5px titles of cards, 17px dialogs, 21px the top bar, 23px the name of a record, 26px a figure, 52px the clock of the shift, 12px table heads and second lines, 11px only in a mark. Large type is set tighter. No capitals. Controls 34px (small 28px). Corners grow with what they are of: 7px inside a control, 10px a control, 16px a card, 22px a sheet. Faces are soft squares.

**The pop-up** is dynaura (`toast.js`, `toast.css`), used as its makers meant it: it opens as a pill, springs open and closes by itself. Give it colours through its `theme` and a typeface through `--dynaura-font`, and nothing else. CSS that sets a size, a `transition` or an `animation` on a part of it makes it stand still, as it once did.

**The viewer** (`MediaPreview.vue`, `components/viewer/`): documents follow the theme and have `ViewerTools`; pictures and videos of a chat or the feed are dark. A new kind of file gets a view of its own there, and its tools only when `handled` says so.

**A page**
- The top bar has the title. A record says its own with `usePageName` (`page.js`): `{ title, parent, to, note }`.
- It begins with `UiBar`: tabs or filters from the left, actions in `#end`, the main one last. One filled button; every other is `severity="secondary"`.
- Lists are `DataTable`s in a `.table-wrap` that reach both edges (`UiSplit`, `.page.flush`). A record opens beside its list (`UiPeek`), and which one is in the address as a ref.
- Figures are a row of tiles (`UiStats`). Pages that are not lists are cards (`UiPanel`).
- `UiState` for a state, `UiSteps` for steps, `UiNotice` for something to know, `UiEmpty` for nothing, `UiFacts` for facts.
- The accent (`--bar`) is worked time. `--success` is in, done or online and stays green in every theme, blue is leave (it steps aside in blue and violet themes), pink is a public holiday, amber asks for attention, red is wrong or cannot be undone. Never colour alone.
- Movement answers what someone did (`lib/motion.js`, `--motion-*`, `--curve-spring`). Nothing loops while people work, but the last tick of a shift that is running and a live dot.
- An animation of a page root uses `backwards`, never `both`: what stays of it holds a panel that covers a phone under the top bar.
- Anything that moves by itself (a canvas, a loop) asks `ui.still` and is not mounted while it is true.
- A dynamic `:is="'button'"` becomes PrimeVue's Button, because that is registered everywhere. Write a plain `<button>`.
- A class in the `<style scoped>` of a parent also reaches the root of a child: `button.bell`, not `.bell`.

**Chat:** `ChannelView` keeps the logic and puts the page together from `components/chat/`. `MessageFrame` is what every message stands in, sent or not; `MessageRow` and `PendingMessage` fill it. The tools of a message float over it and take no room: on hover, on focus, or after a tap (`toolsOf`), and a pull to the right answers in a thread (`lib/pull.js`). What is not needed often is in one menu (`moreItems`): put a new action there, not as an icon on every message.

**Time on a line:** where things stand is worked out in `lib/floor.js` and `lib/clock.js` (the hours of a day, by the company's clock), `lib/ahead.js` (days ahead) and `lib/ticks.js`, which are tested.

**State:** what several components or pages share is in a Pinia store. What a form holds while it is open is a composable beside the stores (`signIn.js`, `profileForm.js`), and what can be tested without a browser is in `lib/`.

**Examples:** `MembersView.vue` with `components/people/PersonPeek.vue` (a list and its record), `LoungeView.vue` with `components/today/` (cards).

## On-device AI

`ai.js` runs rewrite, draft, and summarize on the device: Chrome's built-in model first, then the Transformers.js worker in `workers/ai.worker.js`. `agent.js` turns an Ask AI request into up to three of those tasks, or into search, open, unread, or a clock punch. A draft or reply is sent, and a punch runs immediately. No text of this AI goes to the API. Keep it that way.

- What a model is asked and what is made of its answer is `lib/aiText.js`, which is tested. The models are small: short instructions, examples of the very case, and a check afterwards. A new task gets all three. The people in the examples have names no company has (`EXAMPLE_NAMES`), so one that turns up in an answer is noticed.
- Chrome's model is told what to do in `initialPrompts`. It ignores a `systemPrompt` without a word, and then answers the text instead of rewriting it.
- A rewrite goes line by line (`inPieces`), so a list stays a list, and is held against the original: a lost figure, link or mention is asked for once more and then named (`onLost`). A question stays a question. Text goes in with `documentText` and comes back with `textToDocument`.
- The posts of `#timesheets` are the server's own words (`AttendanceService::postTimesheet`), and `lib/timesheet.js` reads them back into figures without a model. Change the words, what reads them and both tests together.
- A summary keeps only points the conversation bears out (`groundedPoints`), and with a downloaded model what it left out is quoted under them. Models that run without a graphics chip do not summarize: the messages that matter are quoted (`keyLines`), and the card says so.
- What a message may need to know comes from `aiFacts.js`, and `factsFor` picks only what the request is about. Never a reason of leave, and never leave that was not approved.
- To try a model, let a real browser run it: how it does in another runtime says nothing about WebGPU.

## Payroll

`views/PayrollView.vue` has the tabs (`components/payroll/`), `views/PayrollRunView.vue` one payroll. Amounts are whole numbers: enter them with `MoneyField.vue` and show them with `payMoney` from `lib/payroll.js`. The page does not calculate pay; it shows the lines the server made, and only adds them up into columns (`slipColumns`, `slipParts`). `PayPerson.vue` is one person's pay, in Payroll and on their page under People (`#pay`): change it there once. `smack-payroll` on `window` says that something changed.

## Assets

`views/AssetsView.vue` has the tabs (`components/assets/`), `AssetView.vue` one asset, `GatePassView.vue` one gate pass. The words are in `lib/assets.js`. Each control asks for its own permission (`office.can('assets.assign')`), and prices are neither shown nor sent without `assets.prices`. A page loads through `useRecord` or `useRecords` (`records.js`), which look again on `smack-assets`. After a change of your own, call `office.refreshMembers()`: the count in the menu comes with it. Text that offers earlier entries is `SuggestField.vue`, not an editable `Select`, whose list covers the next field.

## Approvals and the bell

`views/ApprovalsView.vue` lists every kind with the words of `lib/approvals.js` and opens the dialog of that kind (`LeaveDecisionDialog`, `employees/DocumentDecisionDialog`, `PayRequestDialog`, `SupplyDecisionDialog`, `SupplyMoneyDialog`); a payroll opens its own page. `stores/notices.js` has what the person was told: `receive` for a live one, `sync` with what `GET /members` says. Both raise `smack-notice` on `window`, and `Shell.vue` says it.

## Supplies

`views/SuppliesView.vue` is the lists, `SupplyRequestView.vue` one request, `components/supplies/SupplyForm.vue` asking. What the viewer may do comes from the server in `request.can`. Times on a signature are shown with `stampTime`, by the clock of the company, so that they match the printed form.

A page that reloads on a live event uses `useRefresh(events, load)` from `refresh.js`, or `useRecord` and `useRecords` from `records.js` for one record and for a list that the server searches and pages; `useChange` there sends a change. A `MoneyField` or `InputNumber` says what was typed when it is left, so do not disable the submit button until it has a value: the first press would do nothing.

## Recruitment

`views/RecruitmentView.vue` has the tabs (`components/recruitment/`: `OpeningList`, `CandidatePool`, `InterviewList`), `JobOpeningView.vue` one opening with its candidates stage by stage, `CandidateView.vue` one candidate with an `ApplicationCard` for each opening. The words, the proposed emails and what is read out of a CV are in `lib/recruitment.js`, which is tested; `lib/cv.js` reads the text of a PDF on the device. What the viewer may do comes from the server in `can`, and an offer amount is neither shown nor sent without `can.amounts`. A page loads through `useRecord` or `useRecords` (`records.js`), which look again on `smack-recruitment`; `recruitment.js` sends and opens a candidate's files. `OfferDialog.vue` saves an offer and, with the switch on, emails it: what it shows under the message (the table, the buttons, the letter) is what goes out. `RecruitAi.vue` is the AI under a text field (what a job is, what it asks for, the message of an email): closed it is one small button, open it is the panel of the feed's AI, and what it writes can be taken back. `views/OfferView.vue` is where the candidate answers, without an account. An interview's time is typed and shown by the clock of the company (`companyClock`, `interviewTime`), not of the device.

## Feed

`views/FeedView.vue` is the page, `components/feed/` its parts: `PostBox` makes a post, `FeedEditor` is where its words are written (TipTap, with `FeedAi` for the wording), `PostCard` shows one, `PostFiles` and `FeedPicture` its pictures and documents, `PostComments` what is written under it, `MentionField` and `FeedText` the words. `stores/feed.js` keeps the posts while the person is elsewhere and asks only for what changed; `lib/feed.js` has what can be tested without a browser (where a changed post goes, the picture grid, mentions). `feedFiles.js` gets pictures, from the bucket into a cache or from this server, and `pictures.js` makes a picture smaller and its small copy before it is uploaded. Posts stand in the days they were made on (`inDays`), with the date beside them where there is room (`UiDateLeaf`) and as a heading where there is not. A pinned post is a line on top that opens (`PinnedPosts`). A card is a sheet of its own on the ground (`.page.loose`), and its pictures reach its edges by its `--pad`; something short that was only said is set larger (`isShort`), something long is folded (`isLong`). New posts of others wait behind a button unless the person is at the top. A post opened by a link (`?post=`) is `feed.linked`, apart from the list: do not put an older post into `posts` while there is more to load (`holds`). Beside the posts on a wide screen is what `feedDigest` finds in them. `smack-feed` on `window` says that something changed; nothing on that event may ask for the people of the workspace.

## HR management

`views/HrView.vue` has the tabs (`components/hr/`), and `office.hrTabs` says which of them someone has: the menu, the router guard and the page all ask it. `office.hr('letters')` says whether the company uses a part. `LetterWrite.vue` writes a new letter and answers a request, also on the Approvals page. `components/FeatureSettings.vue` has the switches of all modules, `HrSettings.vue` how the parts of HR work. `HrOverview.vue` is the dashboard: the marks of today are full, half or empty as well as coloured, so that colour is never the only sign. `LetterAi.vue` is the AI for letters and templates, and starts with the prompt of the template. `LetterEditor.vue` is the only field for the text of a letter: a gap in it is a node, never a bracket. The page beside it is the real PDF.

## Assistant

The company's chatbot is separate from the above and does go to an outside provider. Never send it anything from the composer, a draft or a chat.

- `stores/assistant.js` holds the open conversation and reads the answer with `fetch`, because axios cannot read a stream. The answer goes on while the person is on another page.
- `assistantActions.js` carries out a confirmed suggestion, always with the `input` the server returned from `confirm`. A type without a runner does nothing.
- `AssistantText.vue` is the only thing that shows a model's words.

## Service worker

`public/sw.js` handles push and notification clicks. A change there only reaches people after the worker updates, so test with a hard reload and an unregistered worker.
