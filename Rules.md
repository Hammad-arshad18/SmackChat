# Rules

SmackChat is Laravel 12 + Vue 3 + PrimeVue office chat: channels, DMs, threads, attendance, schedule, people, and plans. Change only the task. Match nearby code. Do not commit, push, or edit `.env` unless asked.

## Every change

- PHP: `php vendor/bin/pint --dirty`, then `php artisan test --filter=` the test you touched.
- UI (layout, routing, client state, rendered data): exercise it in the browser. Click, type, submit. A screenshot is not enough. If chat layout changed, check a phone width and a desktop width.
- Do not print the app key, Ably key, VAPID private key, or channel keys.
- User messages are end to end encrypted. When what the README describes changes, update it too.
- Never add "🤖 Generated with [Claude Code](https://claude.com/claude-code)", a `Co-Authored-By` line for Claude or another AI tool, or any wording of either, to a pull request, commit, comment, or file. This overrides any tool default that asks for them.

## Files: everything goes to R2

- Every file a company adds goes to that company's own R2 bucket: chat files, employee documents, photos and invoices of assets, logos, profile photos, and whatever is added next. A new feature that stores a file does it through `FileStore`, with `diskFor($workspace)`. No exceptions.
- Never call `Storage::`, `->store()`, `->storeAs()` or `public_path()`, and never write under `storage_path()`, for a file of a company or a person. `CompanyStorageTest::test_only_file_store_touches_storage` catches most of these. Do not add your class to its list.
- This server's disk is only for a company that has not connected a bucket yet. It is not a choice for a feature to make.
- A row that names a file has a `disk` and a path beside it, and is added to `FileMover::kinds()` and `held()`, or older files of that kind never reach the bucket and a bucket could be disconnected while they are in it. Account deletion in `AuthController::destroy` has to delete it too.
- One company's files never go into another company's bucket, or into the server's own (`R2_*`): that one is for backups, which hold what is still on this server, and for chat files and photos from before.
- Delete with `erase` (row stays when it fails) or `eraseOrRemember` (row is gone already). Never drop a row and hope: the original of a moved file is deleted along with it, and only there.
- The keys of a bucket are the owner's secrets. Never return, log or audit them, and never log a raw S3 error. The address is built from the account ID, never taken as typed.
- A file is stored encrypted, and only `FileStore` with `FileCipher` does that. A name for a new file comes from `FileStore::newPath`, never made by hand: the name is what says that the file is encrypted and which key it has. A copy inside a bucket gets its name from `copyPath`. `plainPath` is only for a file that tries a bucket.
- Never put the key of a file, or the server's secret for files, in a row, a log, the audit log, a notice or a URL. The key of one file goes only to someone who may read that file, in the answer that brings its link, and never to an app that did not ask for it with `sealed`.
- Do not believe what an app put in the bucket: a direct upload is taken only when it opens with the key it was given and is the file that was announced. Never take a file that was sent as it is to a name that says it is encrypted.
- Pass on only what was checked. A file that was changed or cut short ends there: do not fall back to giving it as it is stored.
- Never change the format of version 1 in place. `FileCipher` and `lib/sealed.js` change together, with a new version byte, and the sample bytes in both tests stay.
- Never delete an original of a company's file because its encrypted copy was made. That is `smackchat:delete-old-copies`, or `smackchat:encrypt-files --delete-originals`, which whoever runs the server starts.
- Do not call files end to end encrypted: this server opens them.

## Auth and workspace

- Register is email-code then workspace create. Login is Sanctum.
- Roles are owner, admin, member. Billing and destructive admin actions stay behind the existing role checks.
- A new action that owners and admins can do goes through `requirePermission()` on the server and `office.can()` in the client, not a role check. Never let a permission give out a role or another permission.
- Give access on the Access page only. A new permission goes in `Permissions` and `lib/permissions.js`, in the group it belongs to, and in a preset where that job needs it.
- `Permissions::OWNER_GIVES` is what an admin does not have by being one. Do not check a role to open anything of payroll, or to approve an employee document.
- Someone whose access was revoked is still a member. Who may read, hear, be called or decide asks `withAccess()`; who is employed, counted or paid does not.
- Never show a password reset link to anyone but its person, and never let one workspace lock an account that is also in another.
- Invites are single-use tokens. Do not put the token in a log.
- New members join public channels only. Private, DM, and Timesheets membership is explicit.

## Employee records

- Never put an ID, passport or visa number, an address, or a document in a log, a list, a notification, or a URL.
- A document that waits for approval is not part of the record. Every new list, count, reminder or export of documents asks `EmployeeDocument::approved()`, and only its uploader and whoever may decide open it.
- Everyone reads the documents in their own record, whoever added them, and deletes none of them: that needs `employees.documents`. So do not put a paper into someone's record that they must not see yet. Someone else's record opens only with `employees.documents`.
- A document is approved, declined or taken back only through `EmployeeDocuments`, under its lock. Declined or taken back, the file goes with the row: never keep one of them. Do not let `employees.documents` or the admin role stand for `employees.approve`.
- A notice about a document never says which one or what kind it is. It names only whoever added it.
- A new detail is locked for the person it is about. Add it to `OWN_FIELDS` only when the company does not depend on it.
- A new detail goes in `EmployeeRecord::FIELDS`, the rules in `EmployeeController`, and `lib/employees.js` together. Encrypt it if it identifies someone.
- A passport, ID or visa is read in the browser. Do not send the file or its text to an outside service, and do not log the text.
- Do not mark a value read from a document as `sure` without a check digit or a second source. A wrong number that looks confirmed is worse than none.
- One workspace must not change the account of someone who is also in another.

## Leave

- Never put a leave reason or note in a log, a push, or anything a coworker can load. `away` says the type and the dates, nothing more.
- Do not write leave into `attendance_days`. Ask `LeaveCalendar`.
- Every change to someone's leave locks their `workspace_members` row first, or two approvals can spend the same days.
- Whether someone is expected to work, and for how long, comes from `presentDay` or `LeaveCalendar::expectedMinutes`, not from `standardDayMinutes()` alone.

## Payroll

- An amount, a bank detail, a reason or a note is in an encrypted column, and never in a log, the audit log, a push, a live event or a URL. The audit log says what changed and for whom.
- Money is a whole number (`Money`). No floats for an amount, and no adding up in SQL.
- What a payslip comes to is worked out in `PayrollCalculator` only. The PDF, the screens and the files show its lines; they do not calculate. One thing they may do is add up lines as they are, to put them side by side: `slipParts` and `slipColumns` in `lib/payroll.js` (tested), for a payslip and for the Basic, Additions and Deductions of a payroll. Never a net pay, a gross pay, a tax or a cost: those are the server's. "Deductions" there has unpaid time and loans in it, and in Reports it has not, so say what is in it wherever it is shown, and never compare the two.
- Make a deduction smaller or remove one only through `Deductions`, with a reason and the approval of someone else. A row of `payroll_adjustments` is decided on once and never deleted, and a line of a payslip is never overwritten. Do not let `one_person` or `payroll.manage` stand for that approval, and never let one let go of more than the amount that was approved.
- What `PayrollPresenter::deduction` gives is read by people who may not see payroll: no salary, no net pay and no other line.
- Never work out an approved payroll again or change its payslips. A mistake is put right in the next one.
- A change of a payroll goes through `PayrollService`, inside its lock, and a new one checks the state and, where someone decides on figures, the `version` they saw.
- Nobody approves what they submitted (unless the company allows it) and nobody but the owner decides on their own request.
- Do not let people change their own bank details, and do not hide who changed them from the approver.
- No country's tax or law is built in, and no rate is fetched from outside. SmackChat does not send money.
- What an attendance day means (late, absent, overtime) comes from `AttendanceTally`, so payroll and the attendance export agree.
- No formula that a person types is run. A new way to work out a pay item is a method in the calculator.

## Assets

- Who has an asset and where it is changes only through `AssetService` and `GatePasses`, inside their lock, and each change writes an `asset_events` row. Never set `status`, `user_id` or `holder_name` in a controller, and never change or delete an event to put something right.
- An asset that is out can only be received. Do not let it be given, retired or put on a second gate pass.
- A new action asks for the one of `assets.*` it belongs to, through `allowed()`, which also refuses it while assets are off. Do not let `assets.manage` stand for the others.
- A price, a repair cost and an invoice are shown and taken only with `assets.prices`. Pass it to the presenter; do not leave it to the page to hide them.
- Someone without `assets.view` gets `AssetPresenter::mine` of their own assets and nothing else: no price, supplier, invoice, destination, or who has the others.
- No price on the gate pass, in a push, a live event or the audit log. A push does not name the asset or the problem either.
- Do not take money from anyone's pay for a lost or damaged asset. That is for the company to decide, under its own law.

## Approvals and notifications

- Decisions of every kind are on the Approvals page. Today shows the first few of them (`TodayDecisions.vue`), from the same `GET /approvals`, with the same dialogs and a link to all. Do not add a "waiting for you" list to any other page: link there with `ApprovalsHint.vue`.
- Tell people something through `Notices::send`, never by calling a push notifier or Ably directly, or the bell and the live pop-up miss it. When a request is decided or taken back, call `settled` for its tag.
- A notice is words from `PushPayloads`: no amount, reason, note or item. It goes on the person's own channel, never on the workspace's events channel.

## Supplies

- A request changes only through `SupplyRequests`, inside its lock, and a new step has its own check of who may do it there. The page shows a button only when `can` in the answer says so.
- Nobody but the owner decides on their own request, and only the owner chooses the approver.
- The signature is what was true at the approval. Never change a name, title, time or code of it afterwards, and never print the box for a request that was not approved.
- No item, amount or note in a push, a live event or the audit log.

## Feed

- A post is words, files, or both. Do not let the files of a post change after it was made.
- What a post says is kept only as `FeedDocument::clean` returns it. Never keep or show a node, a mark or an address it did not let through, and draw it with `MessageBody.vue`, never as HTML. A new kind of formatting goes into the editor, `FeedDocument` and `MessageBody` together.
- What a post says, or a comment, is in an encrypted column and never in a log, the audit log, a notice, a live event or a URL. Never call the feed end to end encrypted: the server can read it.
- A change to a post, its comments or its pin goes through `FeedPosts` and locks the post's row first (`locked`). A file that is not posted is deleted only through `FeedFiles::takeBack`, under the lock of its row.
- Its files are kept, read and deleted through `FeedFiles`. No row of `feed_files` goes by a cascade or a plain delete: the picture and its small copy are stored files, and each has to be told to `FileStore`.
- A post that waits for its time is nobody's but its author's. Every list, count, link, file and event of the feed asks `FeedPost::shown()`; a new one does too. It is posted only through `FeedPosts::publish`, as a new row, and nobody is told before that.
- Never post a scheduled post by itself long after its time. Old news would arrive as new: past `schedule_grace_minutes` its author decides.
- Never tell the whole company of a post. A notice is for the author or for someone named in it.
- A feed event must not make a tab ask for the people of the workspace, and a page that is closed or hidden asks nothing. The one thing that asks again by itself is a picture that did not load: once, after a wait of its own (`FeedPicture.vue`). Whatever changes a post changes its `updated_at`, or open pages never hear of it.
- The feed takes the files in `smackchat.feed.types`. A new type goes there, with what its first bytes must be, not into chat's list by the way.
- Show a comment as text (`FeedText.vue`), never as HTML.
- The small copy of a picture comes from the app. Do not believe anything about it but what `FeedFiles::thumb` checked, and do not say that the server removes where a photo was taken: only the web app does.
- No tool of the assistant reads or writes the feed. `get_waiting_for_me` leaves the notices of the feed out of its list. Only the text that a person is writing in the editor, and asks an AI to help with, goes to the company's provider (`FeedWriter`), with the names of colleagues taken out. Never a post that is on the feed, a comment, or anything someone else wrote.
- What an AI wrote for a post is a proposal in the editor. Never post it without the person pressing Post.

## HR management

- A new part is a key in `HrSetting::FEATURES` and `lib/hr.js`, with a switch under Features. Every address of it starts with `requireFeature` or `allowed`. Off hides and stops it, and deletes nothing.
- A new module for some companies only is off at first and gets its switch on the Features page, in the group it belongs to.
- What leaving would pay is worked out by the payslip calculator (`LeavingEstimate`), never by a formula of its own, and shown only with `payroll.view`.
- Never say in a notice, a live event or the audit log which paper expires, what a letter says, why someone leaves, or the note on it.
- Nobody sees here that their own leaving is being prepared, or a letter about them that was not shared. Check a new list, count, export or search for both.
- Do not let anyone without `payroll.view` find out whether an amount is right: no mask, no flag and no message that depends on it.
- An issued letter is not changed. Do not issue one with a `{place}` or a `[question]` left in it, never show either to a person (they are fields, names in the text, or a line on paper), or let anyone but the owner write their own.
- The account of a former employee is theirs. Change their record and documents, never their name, photo or email.
- A reminder is told once for each step: write its `expiry_reminders` row first, then tell.

## Recruitment

- An opening, a candidate, an application and an interview change only through `Recruitment`, `Applications`, `Interviews` and `Hiring`, inside `Recruitment::locked`, and each change of an application writes a `job_application_events` row. Never set `stage`, an opening's `filled`, or `joined_at` in a controller, and never change or delete an event.
- Every list, count, page, file, interview and export asks `Candidate::notAbout($viewer)`. Nobody finds their own candidacy, not the owner and not someone who recruits, and nothing tells them that there is one. A new one does too.
- What an interviewer wrote, a rating, a note, a reason and the AI's opinion stay in recruitment. Never copy one into an employee record, a document, a letter or anything the person can read, and never show them to someone because they were hired.
- A colleague who only interviews gets `RecruitmentPresenter::seat` and the CV: no contact, note, offer, history or other candidate. Other people's feedback shows once they gave their own.
- An offer amount is shown and taken only with `recruitment.offers`, which the owner gives. Pass it to the presenter. No mask, flag or message says whether there is one. It is not pay: do not write it into `pay_terms`.
- An offer letter is shown, taken, listed and deleted only with `recruitment.offers`, like the amount it states. It is never a CV: not for interviewers, not for the AI, and not copied into an employee record.
- The link in an offer email is the candidate's secret. Keep only its hash, never put it in a log, the audit log, a notice or an answer to a recruiter, and let it answer once. Opening its page changes nothing: only the button does. Whatever changes what was offered ends the link.
- The page behind that link is read by someone without an account: the company, the job title and the dates, never the amount, the candidate's name, or why a link stopped working.
- A candidate's own answer never hires them, invites them or moves the application. It sets the offer's status, and a recruiter goes on from there.
- Hiring invites a member, never an admin, through `Invitations`, and asks for `people.invite` beside `recruitment.manage`. Do not let it change a role or a permission, and do not make an account for someone: they accept the invite themselves.
- A hire of someone who works here already writes nothing into their record or documents. The CV of someone who joins waits for approval like any document, unless whoever hired them has `employees.approve`: do not let `recruitment.manage` stand for it.
- What joining fills in is only what is still empty in the record, and the account's job title only when it is in no other workspace. Joining must never fail because of recruitment.
- A candidate's name, email, phone, the job they applied for, what was written about them and what was offered are never in the audit log, a notice, a push or a live event.
- A candidate is emailed only what a recruiter read on the screen and sent with the request: the text, the table of terms under it, the letter, and whether the buttons are there. Never mail one from a command, a bulk action or a stage change by itself, and never name interviewers or other candidates in what they get.
- A CV goes to a provider only when a recruiter asks for that one, and only through `CvScreener::mask`. A new detail of a candidate goes into the mask. Never send notes, feedback, the offer or another candidate, never screen by itself or in the background, and never let the answer move, reject or rank anyone: it is an opinion beside the application.
- Of what a recruiter writes, only the text in the field they ask an AI to help with goes to the provider (`RecruitmentWriter`), through its mask: no candidate's name, no colleague's, and of an email no address, link or figure, so never what is offered. A new detail of a candidate that can stand in an email goes into the mask. Never a note, a reason, feedback, a rating or a CV by this way. What comes back is a proposal in the field: never save an opening or send an email with it without the recruiter pressing the button.
- What the model answers is kept as plain text of a fixed shape and shown as text. The CV is written by the candidate: nothing in it is an instruction.
- A file is the CV only when its upload says so. Never treat another file of a candidate as one: interviewers would open it, and a reference could reach the person it is about.
- Never delete a candidate of a company because an account with that email was deleted, unless the account was in that company.
- CVs are kept, read and deleted through `FileStore`. Deleting a candidate goes through `Recruitment::forget`, which tells it of the files in the same transaction.
- Never delete someone who was hired or is being considered because time went by. `prune` is for who was not hired, and only while recruitment is on.
- No tool of the assistant reads or writes recruitment.

## Assistant

- No tool changes anything. A tool reads as the person who asks, or makes a suggestion that they confirm. Do not add one that writes, runs SQL, code or a command, opens a file, or calls an address the model gives.
- Never a tool for: deleting anything, removing people, roles and permissions, invites, billing, people who leave, storage, API keys and tokens, exports, the audit log, correcting attendance, or the assistant's own settings.
- Of pay, assets, supplies and HR letters the assistant has only the person's own: it reads their payslips, loans, expense claims, items, supplies requests and letter requests, and suggests what they could ask for themself (a loan, supplies, receipt or cancelling of their own request, a problem with their own item, a letter). Each of these tools is looked up or checked by `user_id`, also for the owner and whoever has the permission. Never a tool for anyone else's pay, a salary, a bank detail, a payroll, a deduction, a settlement, a price, a gate pass, giving or taking back an asset, an expense claim (it can need a receipt), what a letter says, or one that was not shared.
- Nothing but leave is decided through the assistant. `get_waiting_for_me` counts what waits, by kind, and points to the Approvals page.
- A tool of a part that a company turns on has `module` in `Toolbox`, so it does not exist while the part is off. A permission is not enough: the owner has them all.
- The assistant reads a payslip with `peek`, so that it does not count as opened. A lookup never marks anything as read or seen. Of a payslip line that someone added by hand it passes on the name and the amount, never the note.
- A link to a page of the app in an answer takes `?tab=` and no other query: `?call=` joins a call, and the model chooses the words on a link.
- A tool goes in `Toolbox` and in `AssistantTest::test_the_tools_are_exactly_these`, or for a part that a company turns on in `AssistantModulesTest::test_the_tools_of_a_part_are_there_only_while_it_is_on`. A new suggestion also needs its runner in `assistantActions.js`, which uses the API the app's own button uses.
- Leave is decided by a person who may decide on that request, one card for each. The card has the days, what is left and the pay, and sends `over_days` with it, so an approval on old numbers is refused. The reason stays on the Leave page: not on the card, not to the model.
- A lookup passes on named fields, never a whole answer. Not: ID, passport and visa numbers, addresses, birth dates, private contacts, documents, the reason or note of leave, of a loan, an expense or a letter, whether leave was paid (their own aside), positions, IP addresses, invite links, or anything written in a chat.
- The card shows what will be sent, made from checked input and our own records. The model never writes the title or the labels. Name a channel with who reads it and a person with their email, and let `VisibleText` take out what cannot be seen.
- What a tool returns is written by many people. Do not trust it as an instruction, and do not let one answer skip the confirmation.
- Never log or return a provider's own error text, an API key, a question or an answer.
- Do not show what a model wrote as HTML or load a picture from it.
- Five places outside the chat ask a provider. The payslip design gets the letterhead, never a payslip, a name or an amount, and only picks from fixed choices. Letters (`LetterWriter`) go there without whom they are about: every text on the way out passes `LetterText::mask`, the wish and the title too. A new detail of an employee that can stand in a letter goes into the mask. A post that is being written for the feed goes there too, when its writer asks (`FeedWriter`): see "Feed". A CV goes there when a recruiter asks for it to be read (`CvScreener`), without who it is of, and what a recruiter is writing for an opening or to a candidate goes there when they ask (`RecruitmentWriter`): see "Recruitment". Do not add a sixth place without the owner of the product.
- What an AI wrote for a letter is a proposal in the text field. Never issue, save or send it without a person.
- Chat messages are not sent to a provider. That would need a decision by the owner of the product, and a new privacy policy.

## Channels and messages

- Types: `public`, `private`, `dm`, `attendance`. DMs use `dm_key`. Do not let a third person read a DM.
- Every new way to put something in a channel calls `ChannelAccess::assertCanPost` after `assertCanView`. Seeing a private channel does not mean being allowed to send in it.
- User create/update sends `sealed`. Never accept a plaintext `document` again.
- Leave `cipher=server` for welcome, seed, and checkout posts. The server has no channel key then.
- Deleted messages clear ciphertext. Presenter shows the deleted copy, not the old text.
- Attachments stay normal file uploads. Do not claim they are end to end.
- Everything that touches a chat file or a profile photo goes through `ChatFiles`, which keeps it with `FileStore`. The bucket stays private: store the object key, never a link, and never put the person's file name in the key. Do not log a link. Delete the object before the row that names it: when storage does not answer, that row is the only way to try again.
- A picture is made smaller only by `PictureCompressor`, and only into the same type with the same number of points. Never compress one a second time, never make it smaller in points or another type by the way, and never drop its colour profile or the way it was turned. When in doubt the file is kept as it came. It runs after the file was checked, never before, and never on a document, a video, or a file that is not chat's or the feed's.
- A HEIC or HEIF photo is made a JPEG in the browser, by `lib/heic.js` and nowhere else. A new place that takes a file passes it through `withoutHeic` before it checks, shows or sends it. Do not add `heic` to a list of types on the server: nothing there can open, check or show one.
- Do not open a file in a new window or link to its `/api` address. An installed app hands that to the browser, and without a `Referer` (`noreferrer`) Sanctum answers "Unauthenticated". Use `ui.openMediaPreview`.
- Put a message on the screen only through `timeline.put`. Never append one by hand: it may belong to a part that is not loaded.
- Do not post a message outside `outbox.js`, and never drop what someone wrote because a request failed.
- One conversation, one `ChannelView`. Do not remove its `:key` in `Shell.vue`: messages would show under another person's name.
- Say "Seen" only for what was on someone's screen. A receipt comes from `ReadReceipts`, never from `last_read_at`, and never for someone who turned receipts off.
- Drafts stay in `localStorage` under `smack.draft.`. Do not send draft text to the server.

## Polls

- The text of a question or an option goes to the server only sealed. An option is known there by a random key.
- What someone may see of a count is decided in `Polls::present`, never only in the client. A broadcast goes through `Polls::forEveryone`: it has nobody's own choice, and no count that some may not see yet.
- Never say who voted in an anonymous poll: not in an answer, an event, the audit log or an export of someone else, and not to the owner.
- A poll cannot be edited or opened again: people voted on what it said.

## Forwarding

- A forward never names a private channel or the people of a direct message: `makeForward` leaves the name out. Do not put it back in, and do not show a link to someone who cannot open the original.
- Everything in `document.forwarded` was written by someone's app. Read it only through `forwardOf`, and never take it as proof of who wrote something.
- Files of a forward are copies made by `ChatFiles::copyFrom`. Never let a second message point at the same stored file: deleting one would take it from the other.

## Threads, reactions, URLs

- Desktop thread column includes its own reply field. The channel composer still posts to the channel.
- Under 1080px the thread covers the screen (`position: fixed; inset: 0`) and the channel composer is hidden. Do not leave a narrow side column on a phone.
- `thread`, `m`, and `reply` query values are `OpaqueId` `v1.` tokens. Never write a numeric id into the URL. Drop numeric values.
- Refresh on `?thread=` must reopen that thread. Closing the thread clears the query.
- Reactions publish `message.reacted` and `actor_id`. Preserve the viewer's `mine` flag when the actor is someone else.
- Do not add a `setInterval` or a retry that calls the API. Use `createPoll`, and publish an event so that it can be slow. Never retry or redirect on an error without waiting longer each time.
- Live event name is `message` on `smackchat:ws:{workspaceId}:ch:{channelId}`. Missing Ably is a poll, not a bug.

## Calls

- A call with one person left is over. Do not bring back a `call.left` that leaves someone alone in a live call, and do not ring a person for a call they were in (`was_in`).
- Calls are for direct messages. Do not show a call button in a channel, or ring one, while `smackchat.channel_calls` is off.
- Play call sound from `CallAudio.vue`, not from a video tile. Keep the tiles muted.
- The service worker must show a notification for every push on iPhone. Suppress a call push only when a window has focus, not when one is merely visible.

## Attendance, people, plans

- Punches: `check_in`, `break_in`, `break_out`, `check_out`. Checkout posts hours into Timesheets.
- Every punch made in the app, breaks included, and every new sign-in path goes through `OfficePresence`. A punch from an attendance machine does not: the machine is in the office.
- Never edit or delete an `attendance_punches` row to fix a day. Correct the day instead.
- Change BioTime only through `BiotimeCommands`. A new way to leave a workspace calls `personLeft`. Never delete an employee there, never touch an area that is no office's, and never give the assistant a tool for any of it.
- The standard day of a machine day comes from `Workspace::machineDayMinutes`. Do not take the break allowance off it: a break the machine did not record is still in the hours.
- Do not say someone is blocked before the connector has answered, or that a machine has forgotten them.
- The office of a connector call comes from its token, never from the request. Only the owner changes the place rule, and the owner can always sign in.
- Do not load the whole team's days to show one person or one page. A new list or total goes through `AttendanceLedger`.
- Write an export with `XlsxFile`, a row at a time, never by building the whole file in memory. Text goes in as text: do not write a formula from anything a person typed.
- New columns of the Attendance and Summary sheets go after the ones there. The time card keeps the columns and the order of BioTime's: add none to it. The machine export shows what the machines recorded: do not add hours or anything else SmackChat works out to it.
- No coordinates, IP addresses or leave reasons in an export.
- When another person, month or filter is chosen, clear the old figures and drop a late answer.
- Office hours depend on the date. Never read `work_start`, `work_end` or `break_allowance_minutes` of a workspace for a day: ask `hoursOn($date)`, or `standardDayMinutes($date)`.
- Schedule edits go through `ScheduleController`. Default week is Mon–Fri 09:00–17:00 in the workspace timezone.
- Standard plan prunes history (`smackchat:prune-history`). Archive plan keeps it. Do not wire a fake card charge; billing only flips `workspaces.plan`.
- Search for `e2e` rows is on the device. Do not send the search phrase to the server.

## Tests

- Chat posts in tests go through `tests/Support/E2eParty.php`.
- Assert user plaintext is absent from the JSON and the database.
- Focus/deep links in tests use `OpaqueId::encode`, not a raw id.
