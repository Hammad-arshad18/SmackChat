# Backend (`app/`)

Laravel 12 JSON API. Controllers validate and delegate; behavior lives in `Services/` and `Support/`.

## Request path

- Workspace routes sit under `workspaces/{workspace}` with the `workspace` middleware (`EnsureWorkspaceMember`). It resolves the slug, rejects non-members, and puts `workspace` and `membership` on the request.
- Controllers extend `ApiController`. Use `$this->workspace($request)`, `$this->membership($request)`, `requirePermission($request, Permissions::X)` (owner, admin, or someone given it; payroll and `employees.approve` have to be given to an admin too), `requireManager()` (owner or admin only), and `requireOwner()`. Do not re-query membership.
- Channel visibility goes through `ChannelAccess::assertCanView`. Call it on every path that reads or writes a channel, including attachments and calls.
- Sending goes through `ChannelAccess::assertCanPost` as well: a private channel can keep it for chosen people.
- New write routes get a named rate limiter from `AppServiceProvider` (`messages`, `uploads`, `documents`, `search`, `exports`, `presence`, `calls`, `attachments`, `assistant`, `login`, and `feed`, `feed-actions`, `feed-uploads`, `feed-files` for the feed). They are keyed by user, and by IP only for login.

## Messages

- User posts and edits go through `MessageWriter::postSealed` and `editSealed`. The server checks the blob with `E2eSealer::assertMessageBlob` and never decrypts it.
- `MessageWriter::post` is for server-written posts only (welcome, seed, attendance checkout). It stores `cipher=server` with Laravel Crypt.
- `MessageWriter::edit` is the old plaintext edit. No route calls it. Do not wire it back up.
- All message JSON comes from `MessagePresenter::present`. For `e2e` rows it returns `sealed` and leaves `text`, `document`, and `excerpt` empty. Do not add a field that leaks user text.
- Delete clears `ciphertext` and sets `deleted_at`; the row stays so threads keep their shape. The message's files are deleted from storage.
- Push and mail run in `defer()` after the response. Nothing is queued.

## Files

- Keep, read and delete files with `FileStore` only, on `diskFor($workspace)`. `keep()` stores the file and then runs your closure that writes the row. A test fails on `Storage::` anywhere else.
- A new kind of file needs a `disk` column, an entry in `FileMover::kinds()` and `held()`, and its place in `AuthController::destroy`.
- Files are stored encrypted (`Support/FileCipher`). `FileStore` does it by the name of the file, which `FileStore::newPath` makes: give it the folder and the extension, and never build a name yourself. What `FileStore` gives back is always the opened file, so nothing else has to know. A copy inside one disk gets its name from `FileStore::copyPath`.

## Ids in URLs

- `OpaqueId::encode` / `decode` give the stable `v1.` token. Anything that reaches the address bar or a notification link uses it. `decode` returns null for a raw number, so a numeric id never resolves.
- Attachments are fetched by opaque ref too; a numeric attachment id is a 404 by design. An unconfirmed upload has a ref of its own that only its uploader can confirm.

## Crypto formats

`E2eSealer` documents the wire formats in its class comment (wrap, backup, message, HKDF info strings, AAD). `resources/js/e2e.js` implements the same formats in the browser. Change both or neither, and bump the version byte rather than altering `0x01` in place.

## Realtime and calls

- `AblyPublisher` is the only place that talks to Ably. Channel names come from its helpers (`messageChannel`, `shiftChannel`, `workspaceEventsChannel`, `typingChannel`); do not build the strings elsewhere.
- Token capability is scoped to one workspace. `SecurityTest` asserts this; keep it passing when touching `capability()`.
- When a change should show in other people's open tabs, call `$ably->announce($workspaceId, 'member.changed')` or the like. It runs after the response and carries no data. Clients no longer poll often enough to notice by themselves.
- To tell chosen people something, use `Notices::send` with a payload from `PushPayloads`: it fills the bell, publishes to each person's own channel and sends the push.
- A missing key means `publish` does nothing and the client polls. Do not treat that as an error.
- `CallService::signal` restores the trailing CRLF on SDP that `TrimStrings` removed. Leave that guard in.

## Attendance

`AttendanceService::punch` owns the state machine. `OfficePresence` decides whether a person is at the approved place (GPS radius, office IPs, either, or both) for punches and guarded sign-in. Machine punches go through `MachineAttendance`, not `punch`. Totals come from `AttendanceCalculator`; working-day and holiday rules from `ScheduleInspector`. Timestamps are stored in app time; the work date and schedule are worked out in the workspace timezone. `Carbon::timezone()` mutates, so copy before converting a value that will be saved.

## Payroll

`Services/Payroll/`: `PayrollBuilder` gathers what a draft is made of and calls `Support/PayrollCalculator`, `PayrollService` changes the state inside one lock for each company, `PayRequests` handles loans and expenses, `PayrollPresenter` makes the JSON, `PayrollWorkbook` and `PayslipPdf` the files. Read "Payroll" in `Rules.md` first.

## Assets

`Services/Assets/`: `AssetService` changes who has an asset, `GatePasses` lets it out and back in, `AssetPresenter` makes the JSON, `GatePassPdf` the paper, `AssetNotices` the live event and the pushes. `Concerns/HandlesAssets` has what the controllers share: start each action with `allowed($request, Permissions::ASSETS_…)`. Read "Assets" in `Rules.md` first.

## Supplies

`Services/Supplies/`: `SupplyRequests` has the steps of a request and who may do each, `SupplyPresenter` makes the JSON, `SupplyRequestPdf` the form, `SupplyNotices` the live event and the pushes. Read "Supplies" in `Rules.md` first.

## Feed

`Services/Feed/`: `FeedPosts` has posts, comments, reactions and what an account takes along when it is deleted, `FeedFiles` the uploads, small copies, links and the nightly sweep, `FeedPresenter` the JSON, `FeedWriter` asks the company's AI to help with a post that is being written, `Feed` the status and the count of new posts, `FeedNotices` the two live events and the notices. `Concerns/HandlesFeed` has what the controllers share: start each action with `feed($request)` or `post($request, $ref)`, which are a 404 while it is off. What a post says is a document that `Support/FeedDocument` makes safe before it is kept. Read "Feed" in `Rules.md` first.

## HR management

`Services/Hr/`: `Overview` makes the dashboard, `Expiries` the list and the reminders, `Letters` the steps of a letter with `LetterText`, `LetterPdf` and `LetterWriter` (the company's own AI), `Departures` the steps of leaving, `People` who works here and who did, `HrNotices` the live event and the notices. `Concerns/HandlesHr` has what the controllers share: start each action with `allowed($request, HrSetting::…, Permissions::…)`. Read "HR management" in `Rules.md` first.

## Recruitment

`Services/Recruitment/`: `Recruitment` has openings, the pool of candidates, who sees what, and the lock every change runs in; `Applications` the stages, the offer and the history; `Offers` the email of an offer, its letter and the link the candidate answers with; `Interviews` the rounds and the feedback; `Hiring` the hire, the invite and what joining fills in; `CandidateMails` the emails; `CvScreener` asks the company's own AI about a CV; `RecruitmentWriter` asks it to help with the words of an opening or of an email, without who they are about; `RecruitmentPresenter` makes the JSON. `Concerns/HandlesRecruitment` has what the controllers share: start each action with `allowed($request, Permissions::RECRUITMENT_…)` or `on($request)`, and find rows with its `candidate`, `application` and `interviewOf`, which leave out the viewer's own candidacy. Read "Recruitment" in `Rules.md` first.

## Assistant

`Services/Assistant/`: `AnswerWriter` is the loop, `Toolbox` the list of tools, `Lookups` reads through the controllers, `Suggestions` makes cards, and there is one class for each provider. No tool writes. Read "Assistant" in `Rules.md` before adding one. A controller method that `Lookups` calls must stay free of side effects.

## Migrations

Add a new migration; do not edit a shipped one. It must run on MySQL 8 and on the SQLite used by tests.
