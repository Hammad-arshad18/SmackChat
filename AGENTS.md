# SmackChat

Office chat for one company workspace. Laravel 12 API, Vue 3, Vite, PrimeVue, MySQL, Sanctum. Ably for live messages. Hostinger deploy via `deploy.sh` and `.github/workflows/ci-cd.yml`.

`README.md` is the overview for people new to the project. This file is the source of truth for behavior; when they differ, this one is right. User-written messages are end to end encrypted.

Do not scan `vendor/` or `node_modules/`. Start in the file map below.

## Product

- Sign in, or register with an email code (`AuthController`). A new account creates a workspace (`WorkspaceProvisioner`).
- Roles: owner, admin, member. Owner runs billing and is on Timesheets from the start.
- Extra access: the owner can give someone single permissions on top of the role (People → Access), for example HR reading everyone's attendance. Admins have all of them but payroll, which the owner gives to them like to anyone else. See "Permissions".
- Channels: `public`, `private`, `dm` (slug `dm-{pair}`, `dm_key` is the two user ids), `attendance` (the Timesheets ledger).
- New workspace gets `#general` and `#timesheets`. A welcome post is `cipher=server`. Public channels gain each new member.
- A private channel can keep sending for chosen people (`channels.posting` = `everyone` or `chosen`, `channel_user.can_post`). See "Who can send".
- Composer: bold, italic, underline, strike, lists, quote, code, links, emoji, @mentions, attachments, drafts in `localStorage` (`smack.draft.`).
- Threads, reactions, edit, delete, copy. Search is ⌘K (`CommandPalette.vue`) plus in-channel search.
- Today (`LoungeView`): shift, timer, unread, presence. Attendance heatmap, CSV export, schedule, holidays.
- Leave (`LeaveView`): types with a yearly quota, requests, an approver, half days. See "Leave".
- Payroll (`PayrollView`, `PayrollRunView`): salaries, payslips, taxes the company sets up itself, approval, advances, expenses and final settlements. Off until it is turned on in Settings. Every plan has it. See "Payroll".
- Assets (`AssetsView`, `AssetView`, `GatePassView`): what the company owns, who has it, and the gate passes it leaves the office with. Off until it is turned on in Settings. See "Assets".
- Approvals (`ApprovalsView`): every request that waits for someone's decision, in one list. See "Approvals and notifications".
- Supplies (`SuppliesView`, `SupplyRequestView`): people ask for office supplies, someone approves with a digital signature, and the form is printed. Off until it is turned on in Settings. See "Supplies".
- HR management (`HrView`, `DepartureView`): a dashboard, expiry reminders, letters, offboarding with former employees, and a gratuity estimate. Off until it is turned on in Settings → Features, and each part by itself. See "HR management".
- Features (Settings → Features, `FeatureSettings.vue`): the switches of everything beside chat, in groups, so a company that needs only chat sees none of it. HR, Payroll, Assets and Supplies have a section of their own in Settings only while they are on. Attendance and Leave have no switch.
- Plans: `standard` keeps history `SMACKCHAT_RETENTION_DAYS` (90). `archive` is forever at `SMACKCHAT_ARCHIVE_PRICE_CENTS` (700) per person. Not a real card charge. `smackchat:prune-history` deletes old standard-plan rows.
- Polls in public and private channels. See "Polls".
- Calls: WebRTC audio/video from the header of a direct message. The server is only the switchboard. Channels have none: `SMACKCHAT_CHANNEL_CALLS` (`smackchat.channel_calls`, off) hides the buttons (`workspace.calls.channels`) and `POST /calls` answers 422 for a channel. Turned on, a channel has huddles: free `standard` is one-to-one, `archive` adds groups up to `SMACKCHAT_CALL_GROUP_LIMIT` (8). What this file says about huddles is for that case. In a DM the UI says "call"; in a channel it says "huddle". The callee gets an incoming screen laid out like a phone's own (full screen under 640px, a corner banner on wider screens) with round Decline and Accept buttons, a ringtone, a title flash, and a system notification when permitted. The ringtone is chosen in Settings (Marimba, Classic, Chime; `preferences.ringtone`) and drawn with Web Audio in `lib/ringtone.js`, so there is no audio file. The call stage has a full-screen toggle and a 45-second ring / 60-second no-answer timeout.
- Realtime key: the owner can put the workspace's own Ably key in Settings. It is encrypted at rest, never shown again, and minted into short-lived tokens. Without a workspace or server key the app polls.
- Storage: the owner connects the company's own Cloudflare R2 bucket in Settings → Storage, and every file of the company goes there. See "Files".
- Push (VAPID) and a PWA (`public/manifest.webmanifest`, `public/sw.js`). Theme: light, dark, system.
- Tock, the assistant (`AssistantView`, `AssistantFloat`): the company's chatbot, turned on by the owner or an admin with the company's own API key. It answers through Claude, ChatGPT or OpenCode, so what is asked leaves SmackChat. See "Assistant". It is not the on-device AI below.
- On-device AI (`ai.js`, `agent.js`): Chrome Gemini Nano first, otherwise the Transformers.js worker. Rewrite, draft, and summarize run locally. Ask AI can run up to three actions on the device — draft, reply, rewrite, summarize, search, open, unread, or a clock punch. A draft or reply is sent, and a punch runs immediately. No request of the on-device AI reaches the API. Models download once into `transformers-cache`; when one cannot start (memory/GPU), the next candidate runs in a fresh worker and the choice is remembered. Phones run WASM only: iPhone/iPad and Android under 6 GB get SmolLM2 135M (q8, ~140 MB), larger Android gets 360M first. A model that crashed the visible tab is recorded (`smack.ai.localAttempt` → `smack.ai.localBlocked`) and skipped; deleting the model in Settings clears that. A silent worker is stopped by a watchdog, and an idle or backgrounded phone worker is terminated to free memory.

## Pages

| URL | View |
| --- | --- |
| `/login` | `AuthView.vue` |
| `/invite/:token` | `InviteView.vue` |
| `/app` | `RedirectHome.vue`: opens the person's workspace, or says so when they are in none |
| `/w/:slug` | Today, `LoungeView.vue` |
| `/w/:slug/c/:channel` | `ChannelView.vue` |
| `/w/:slug/attendance` | `AttendanceView.vue` |
| `/w/:slug/leave` | `LeaveView.vue` |
| `/w/:slug/payroll` | `PayrollView.vue`, while payroll is on (`payroll` in the router, enforced in `Shell.vue`). `?tab=` and `?person=` say what is open |
| `/w/:slug/payroll/:payroll` | `PayrollRunView.vue`, needs `payroll.view` |
| `/w/:slug/assets` | `AssetsView.vue`, while assets are on (`assets` in the router, enforced in `Shell.vue`). Tabs `?tab=all`, `passes` and `mine`; without `assets.view` only `mine` |
| `/w/:slug/assets/:asset` | `AssetView.vue`, needs `assets.view` |
| `/w/:slug/assets/passes/:pass` | `GatePassView.vue`, needs `assets.view` |
| `/w/:slug/approvals` | `ApprovalsView.vue`: what waits for the viewer, `?tab=decided` what they decided. In the menu for people who decide on something |
| `/w/:slug/supplies` | `SuppliesView.vue`, while supplies are on (`supplies` in the router, enforced in `Shell.vue`). `?tab=all` for people who see everyone's |
| `/w/:slug/supplies/:supply` | `SupplyRequestView.vue`: their own, or any for those people |
| `/w/:slug/hr` | `HrView.vue`, for whoever has a tab there (`office.hrTabs`, `hr` in the router, enforced in `Shell.vue`). `?tab=overview\|expiries\|letters\|leaving\|gratuity`; with `gratuity`, `?person=` and `?on=` |
| `/w/:slug/hr/leaving/:departure` | `DepartureView.vue`, needs `hr.offboarding` |
| `/w/:slug/hours` | `HoursView.vue` |
| `/w/:slug/members` | `MembersView.vue` |
| `/w/:slug/members/access` | `AccessView.vue`, the owner only (`ownerOnly` in the router). `?person=` is who is open, `?by=permission` the other way around |
| `/w/:slug/members/:person` | `EmployeeView.vue` |
| `/w/:slug/assistant/:conversation?` | `AssistantView.vue`, while the assistant is on (`assistant` in the router, enforced in `Shell.vue`) |
| `/w/:slug/settings` | `SettingsView.vue` |
| `/w/:slug/billing` | `BillingView.vue`, owners and admins only (`managersOnly` in the router, enforced in `Shell.vue`) |

Shell and nav: `Shell.vue`, `WorkspaceNav.vue`. Each person can arrange the menu (Arrange menu, `MenuOrder.vue`): `users.menu` is their order of page keys, with `more` before the folded ones, saved with `PATCH /me`. Null is the usual order. Router: `resources/js/router.js`. API: `routes/api.php`.

## Chat behavior

- User posts send `sealed`, not a plaintext document. `messages.cipher` is `e2e` or `server`. Server posts (welcome, attendance checkout) stay `server`.
- Presenter returns `ref` and `parent_ref` (`OpaqueId`, `v1.` token). Address bar uses those. Numeric ids stay in JSON only.
- Every conversation has its own `ChannelView`: `Shell.vue` keys it by workspace and channel, so a slow answer or a send can never land in the chat opened next. After an `await`, ask `here()` before touching the address or a read mark.
- What is loaded of a conversation is in `lib/conversation.js` (one `lib/timeline.js` for the conversation and one for each opened thread); `conversations.js` keeps the 12 opened last in memory, so going back shows one at once. `ChannelView` only draws it.
- `GET …/messages` answers with a page: the newest 40, `before=<id>`, `after=<id>` (100) or `focus=<ref>` (around a message, in a thread too with `parent_id`). `has_more` is older, `has_newer` is newer. `since=<synced_at of the last answer>` brings everything that changed, replies, deletions and reactions included, or `reset: true` when that is over 200 messages. So whatever changes a message must change its `updated_at`.
- Loading a conversation marks it read unless `peek=1`. The web always peeks and posts `/read` when the newest message is on the screen of a focused window. `first_unread_id` (`first_unread_ref`) is where the "New" line goes. `/read` is sent at once when a conversation opens and at most every few seconds after that.
- Read receipts (`ReadReceipts`, `lib/receipts.js`): `channel_user.last_seen_message_id` is the newest root message a person has had on the screen. It only moves forward. `POST …/read` takes that `message_id` (without one, the newest counts), and a `GET …/messages` without `peek` sets it too. `last_read_at` is only for the unread count: read-all and member changes move it, so never read a receipt from it.
- The first page, `focus` and `since` answers carry `receipts`: `{seen: [{user_id, message_id}], hidden: [user_id]}` for the others in the conversation, or null when the viewer shares nothing. The event `read` (`user_id`, `message_id`) says it live in a DM only; in a channel it would multiply by everyone, so there it comes with the next poll and when the list is opened. Threads have no receipts.
- `users.read_receipts` (Settings → Profile, `PATCH /me`) turns them off both ways. Nothing is recorded while they are off.
- Sending goes through `outbox.js` (`localStorage`, `smack.outbox.{userId}`): the message shows at once, waits without a connection, and is sent in order with a `client_id`. Only SmackChat's own refusal is final; then it stays with Retry and Delete, in its conversation and in the menu (`UnsentMessages.vue`), because that conversation may be gone. `sender_id` makes the server refuse one person's message under another's session (401, so it waits). Files of a message that was tried are never deleted from here: it may have arrived without an answer. Logging out asks first and clears it.
- Pictures download when they are scrolled near, videos and documents when they are opened.
- Every file opens inside the app, in `MediaPreview.vue` (`ui.openMediaPreview`): pictures, videos, PDFs and text are shown, the rest gets a Download button. Employee documents go through it too, marked `private` so they are never cached.
- Open thread sets `?thread=<parent ref>` so refresh reopens it. Search and notifications use `m` and `reply` refs, then the thread replaces them.
- Desktop: thread is the right column; its reply field is inside the panel; the channel composer stays under the transcript. At `max-width: 1080px` the thread is `position: fixed; inset: 0` and the channel composer is hidden.
- Reactions broadcast `message.reacted` with `actor_id`. The client keeps the viewer's `mine` flag unless they are the actor.
- Ably channel `smackchat:ws:{workspaceId}:ch:{channelId}`, event `message`. No `ABLY_KEY`: the open chat polls. That is expected.
- Ably brings changes; polling is a slow safety net. Every repeated request goes through `createPoll` in `resources/js/lib/poll.js`, which waits longer after each failure and pauses a hidden tab. Hostinger allows 20 new database connections a second and puts a CAPTCHA in front of the site on a flood, so a tab must never ask a struggling server faster. An idle tab with Ably makes about 3 requests a minute, without it under 30.
- An event is published after the change is saved (`DB::afterCommit` inside a transaction). Clients look as soon as they hear it, and a ring that came before its call was saved did not ring.
- Workspace events on `smackchat:ws:{workspaceId}:events` (`AblyPublisher::announce`) carry no data, because every member hears them: `member.changed`, `channel.changed`, `attendance.changed`, `leave.changed`, `payroll.changed`, `assets.changed`, `supplies.changed`, `hr.changed`, `notices.changed` (more than 25 people were told something), `assistant.changed`, `keys.needed` (a new device has no keys), `keys.shared`. Each client then asks for what it may see. A change people should see at once needs one of these.
- The Ably pass names the channels it opens and runs out. `realtime.js` renews it (`authCallback`; the pass must have `issued` or Ably refuses it) and gets a new one before following a new channel. `realtimeConnected()` is true only while the line is open.
- When a workspace cannot load, `Shell.vue` stays put and tries again, later each time. It goes to `/login` only when SmackChat itself answers 401, 403 or 404. Sending people there on a server error brought them straight back, dozens of times a second, and got the site blocked.
- Huddle signals ride the same channel on event `call` (ring, joined, left, signal, ended). SDP/ICE rows live in `call_signals` and are also polled over HTTP, so calls work without Ably. The channel capability is unchanged; only the server publishes `call`. Signaling is not end to end: SDP/ICE is readable by the server and cleared when the call ends.
- SDP must end with CRLF. Laravel's `TrimStrings` strips it, so the client appends it on send and receive and `CallService::signal` restores it before storing. Do not remove that guard: Chrome rejects the description with "Invalid SDP line" and the call connects to nothing.
- A new call also sends a Web Push (`WebPushNotifier::ring`) so a closed tab is notified. It has a short TTL, topic `call-{id}`, and an `expires_at`; the service worker shows Answer and Decline buttons on Android. Tapping it opens `/w/{slug}/c/{channel}?call={id}`; the client joins that call once and removes the query (`&decline=1` declines instead). When the call ends, `cancelRing` replaces the ring with "Missed call" for people who never joined. The notification's title is the caller's name and its body is `Incoming voice call`, `Incoming video call`, or `Huddle in #channel`; the in-app screen uses the same words. A closed web app can notify, but it cannot ring like a native phone or open the phone's own call screen: no browser gives a website CallKit or Android's full-screen call intent. That needs a native app.
- Decline: `POST /calls/{id}/decline`. In a DM it ends the call; in a channel it only tells the caller (`call.declined`).
- Hanging up: a call needs two people. `leave` ends the call (`call.ended`) when nobody is left, or when one person is left after someone else had joined, so the other side is never left in an empty call. A group huddle goes on while two or more are seated. The stale sweep applies the same rule. `calls/active` marks a call the viewer already left with `was_in`; the client never rings for it again.
- A tab that reloads or closes mid-call sends `leave` on `pagehide`. The seat is also kept in `sessionStorage` (`smack.call.seat`) and given back on the next load, because the goodbye does not always reach the server.
- Voices play from one `<audio>` per person (`CallAudio.vue`, fed by `remoteAudio` in the store), never from the video tiles. A voice call's stream carries a video track with no frames; a `<video>` waiting for that frame stayed silent, which is why voice calls had no sound. Tiles are muted and show picture only.
- Ringing in the background: the ringtone is one looping audio buffer (not `setInterval`, which a hidden tab slows to once a minute). When the app is open but not focused, `CallDock` raises a system notification with the push's tag (`smack-call-{id}`) and the service worker rings unless a window has focus. On iPhone every push shows a notification; a silent push there gets the subscription dropped.
- A call nobody answers ends after `SMACKCHAT_CALL_RING_SECONDS` (75). `smackchat:sweep-calls` runs every minute and does this even when the caller's tab is gone.
- WebRTC: no peer connection is built until the mic is open (a peer built earlier had no audio sender, so audio went one way). Every signal carries `_s` (the tab's session) and `_c` (the connection); a new value means the other side reloaded or rebuilt, and the old connection is replaced. A join deletes that person's old signals and always publishes `call.joined` (`rejoin: true` when already seated). Signal polling has its own limiter, `call-signals`.
- A workspace Ably key replaces `ABLY_KEY` for that office. Tokens are scoped to that workspace.
- Conversation keys: each conversation has one key, kept on the server once for every device, wrapped for that device. A page load asks `GET /workspaces/{slug}/keys?device={id}` once (`E2eController::index`, `syncChannelKeys` in `e2e.js`): for every conversation the person can read it answers `wrap` (this device's copy), `started` (someone has the key), `missing` (ids of devices without it) and `backed_up`, plus `devices` for the ones that are missing somewhere. Nobody else's copy is in it, so it stays small in a large company. The same answer says who a key still has to be given to (`shareHeld`: on `keys.needed`, and as a safety net every 10 minutes with Ably, every minute without). `GET` and `PUT …/channels/{channel}/keys` are for one conversation: opening one whose key is missing, creating a key, handing one out, and the mobile app. Keys are kept in memory only, so every load asks again.
- E2E search does not send the query string. The API returns recent visible rows; the browser decrypts and filters.
- Push text for a user message is `New message`.
- Attachments are files the server can read. They are not end to end.
- Profile photos (`ChatFiles::keepAvatar`, key `avatars/{user}/{uuid}.{type}`, `users.avatar_disk`) go to the bucket of the company the person has open. They are not linked to: `GET /api/avatars/{user}` reads the photo through this server for anyone who shares a workspace with the person, so the web and mobile apps keep one address. `avatar_url` carries `?v=` made from the key, so it changes only when the photo does and browsers keep their copy for a week. When the person leaves that company the photo is taken out of its bucket (`FileMover::takeOutPhoto`).
- Direct upload: `POST /workspaces/{slug}/channels/{channel}/attachments/uploads` (`name`, `size`) → `{upload, method, url, headers, expires_at}`; the app sends the file to `url` with exactly those `headers`, then `POST …/attachments/uploads/{upload}` → `{attachment}`. Only then can a message use it. The first call is 409 while the company has no bucket that browsers can reach; then send the file through `POST …/attachments`. `workspace.uploads` (`direct`, `types`: extension → largest size) says so beforehand.
- `confirm` copies the file to a new key before checking its size and first bytes, because the upload link still works for a few minutes. Do not check the uploaded key and keep it. `attachment_uploads` rows stay until `smackchat:prune-history` has cleared what is behind the old link.
- Download: `GET /attachments/{ref}/link` → a 10-minute link, for attachments with `direct: true`. When `expires_at` is null the link is this server's own address and needs the sign-in. `GET /attachments/{ref}` streams any file through this server and `POST …/attachments` still takes a multipart upload; the mobile app uses both.
- A file goes from storage when nobody can see it any more. Deleting a message deletes its files after the response (`ChatFiles::deleteFrom`). `DELETE …/attachments/uploads/{upload}` takes back an upload that was not sent, at any stage; 409 once it is in a message. The composer calls it when a file is removed or the person leaves the chat, and the mobile app should too. `smackchat:prune-history` clears the rest each night (`sweepUnused`): files never sent after 3 days, and files still there after their message was deleted.
- `DELETE /attachments/{ref}`: the uploader, or `chat.moderate`. Deletes the object, then the row. Types and size limits: `smackchat.uploads` in `config/smackchat.php`.

### Polls

- A poll is a message with `poll` beside `sealed` in `POST …/messages`: `options` (2 to 12 random keys), `max_choices` (1, a limit, or 0 for any number), `anonymous`, `results` (`always`, `voted`, `closed`), `allow_add`, `closes_at`. Public and private channels only, never in a thread. It goes through the outbox like any message, and it is not edited (422).
- The question and the options are in the sealed document: `document.poll` = `{question, options: [{key, text}]}`. Its `content` holds the same as a paragraph and a list, for an app that does not know polls. So the server counts keys and cannot read what is asked. It can read the votes.
- `Polls` owns the changes; `polls`, `poll_options` and `poll_votes` go with the message when it is deleted or pruned.
- `PUT /messages/{message}/poll/votes` (`options`) takes everything the person chooses, so sending it twice is harmless and `[]` takes the vote back. Whoever reads the channel can vote, like reacting. 422 once it is closed.
- `POST …/poll/options` (`key`, `sealed`) adds an option when `allow_add` is on, for people who can send there; 20 at most. Its sealed document says its own key (`option.key`), so one text cannot be shown under another.
- `POST …/poll/close`: the author, or `chat.moderate` (then in the audit log). `smackchat:close-polls` closes what has reached `closes_at`, every minute; votes stop at the time itself.
- `message.poll` in an answer is for its viewer: `results_shown` says whether `votes` are there, `mine` is their own choice, `voters` is how many people voted. `GET …/poll/votes` has the names by option key, 403 for an anonymous poll or while the results are hidden.
- The event is `poll.changed` on `message`, with the message and without who it was. In every broadcast `mine` is null, and `votes` too unless everyone may see them. The client keeps what it knew (`keepMine`); a tab that may see the count then asks within some seconds.

### Files

Every stored file goes through `FileStore`, the only class that keeps, reads or deletes one. The rule is in `Rules.md`.

- `storage_buckets` (`StorageBucket`) has a company's R2 bucket: account, bucket and both keys encrypted. One is `active`. `FileStore::diskFor($workspace)` gives its disk, `bucket:{id}`, or `local` while the company has none.
- What a file's `disk` says: `bucket:{id}`, `local` (`storage/app/private`), or `r2`, the server's own bucket from `R2_*`, which holds backups, and chat files and photos from before companies had their own. Nothing new of a company goes to `r2`. Columns: `attachments.disk`, `attachment_uploads.disk`, `employee_documents.disk`, `expense_claims.disk`, `asset_files.disk`, `users.avatar_disk`, `workspaces.logo_disk`.
- `GET|PUT|DELETE /workspaces/{slug}/storage` (`StorageSettingsController`), owner only. `BucketCheck` writes, reads and deletes a small file before keys are saved. New keys for the same bucket change its row; another bucket becomes a new one, and the former stays readable until it is empty. Disconnecting is 409 while files are in it or in a former one.
- `direct` on a bucket: a browser got through to it (`POST` then `PUT …/storage/browser-check`), so its CORS policy is in place. Then `workspace.uploads.direct` is true and apps upload and download chat files straight. Otherwise files go through this server and still end up in the bucket. Employee documents, logos and photos always go through this server. `FileStore::response` asks the bucket once for a file: it is a 404 when there is none, so do not ask `exists` or `size` before it.
- `smackchat:move-files` (every minute, `FileMover`) brings a company's older files into its bucket. A row points at the copy only after the copy was checked. Originals stay, listed in `stale_files`, until `smackchat:delete-old-copies`; deleting a file deletes its original as well. Moving, connecting and disconnecting lock the workspace row, so nothing is moved into a bucket that was just replaced. A source that does not answer is skipped and the rest goes on. A round with nothing but missing or failed files rests for an hour (`--now` does not wait).
- `stale_files` without `now_path` are files storage would not delete. `smackchat:prune-history` tries them again each night and forgets former buckets, keys included, once nothing is in them. Deleting an account writes its files there first, and the bucket of a deleted company (`workspace_id` null) is kept for that, 30 days at most.
- Changing `APP_KEY` makes every bucket's keys unreadable, and with them the files, until the owner enters them again.

### Who can send

- `PUT /workspaces/{slug}/channels/{channel}/posting` (`posting`: `everyone`|`chosen`, `poster_ids`), for people with `chat.moderate` who are in the channel. Private channels only. `POST /channels` takes the same two fields. Written to the audit log.
- `ChannelAccess::assertCanPost` is the rule. It covers a new message, a thread reply, an edit, a file, the topic and description, and starting a huddle. Reading, reacting, deleting your own message and joining a huddle stay open to everyone in the channel. The owner, admins and people given `chat.moderate` can always send.
- `GET /channels` returns `posting`, `poster_ids` and the viewer's own `can_post`. Clients hide the composer on `can_post: false`; the mobile app must do the same, or its sends get a 403.
- A resend with a known `client_id` is answered before the rule is checked, so the outbox does not report a message that already arrived as failed.
- Removing someone from the channel forgets that they could send. Choosing `everyone` clears the list.

## Mobile app (bearer tokens and native push)

The React Native (Expo) app has no cookies. It signs in for a Sanctum bearer token (`Authorization: Bearer <token>`), which every `auth:sanctum` route accepts.

- The app is the same for every company, so it asks for the server's address first. `GET /api/mobile/server` (`MobileServerController`, no sign-in) → `{app: "smackchat", api, name, push: {fcm_project}}`. `name` is `SMACKCHAT_SERVER_NAME`. Anyone can read it: never add a workspace, a person or a count. `api` goes up only when older apps would stop working.
- QR codes (`QrCode.vue`, `lib/phoneApp.js`) hold plain web addresses and are drawn in the browser. The company's (`{origin}/login`, on the sign-in page and in Settings → Workspace) has no secret and is reused by everyone. The one of an invite (People) is the invite link, so it works once. Neither signs anyone in. On a phone, `/login` and `/invite/:token` offer to open the app: `smackchat://connect?server=` and `smackchat://invite/{token}?server=`.
- The invitation email (`InvitationMail`, `mail/invitation.blade.php` and its plain text) has the invite link, the company address the app asks for, and the Google Play link with a QR code, unless `SMACKCHAT_PLAY_STORE` is off. The QR code is a picture made beforehand (`public/brand/play-store-qr.png`) and has no invite in it. Both pictures go inside the email.
- `POST /api/mobile/login` (`email`, `password`, `device_name`) → `{user, token}`. Same lockout as `/api/login` (email + IP, 5 tries, 300 s), and the two share the counter.
- Registration starts at `POST /api/register` as in the browser, then `POST /api/mobile/register/verify` (`email`, `code`, `device_name`) → 201 `{user, token, workspace_slug}`.
- `POST /api/mobile/invitations/{token}/accept`: a new person sends `name`, `password`, `password_confirmation`, `device_name` → `{user, token, workspace_slug}`. Someone already signed in sends their bearer token instead and gets `token: null`.
- `POST /api/mobile/logout` deletes the current token and the push tokens registered under it. `/api/logout` also revokes a bearer token when one is sent. A password reset revokes every token.
- Tokens are named `mobile:<device_name>`. The checks live in `Api/Concerns/SignsPeopleIn`, shared with `AuthController` and `InvitationController`; change them there, not in one controller.
- `PUT /api/push/native` (`platform` ios|android, `kind` expo|voip|fcm, `token`) and `DELETE /api/push/native` (`token`) keep `device_push_tokens`. `voip` is iOS only, `fcm` Android only. An Android app of another Firebase project than this server's (`push.fcm_project`) registers `expo`, because Firebase would refuse this server. A sign-in on Android has one of the two: registering one removes the other.
- `NativePushNotifier` runs next to `WebPushNotifier` in the same `defer()`s, with the same payloads (`App\Support\PushPayloads`). Messages go to Expo tokens (iOS) and as FCM data messages to Android. Rings go to iOS as an APNs VoIP push and to Android as a high-priority FCM data message, so the phone rings while the app is closed; a person with only an Expo token gets an Expo notification instead (channel `calls`, category `incoming-call`), and an Android phone on Expo always does, with the payload's `tag` so that "Missed call" replaces the ring. `cancelRing` sends `type: call-ended` the same ways, plus a "Missed call" Expo notification for people without FCM.
- FCM data follows the expo-notifications Android shape, so the phone draws it with the app closed: `title`, `message` (the text), `channelId` (`messages` or `calls`), `categoryId`, `tag`, and `body` = the payload as JSON (the app's notification data). The other payload fields stay flat. The ring's `tag` (`smack-call-{id}`) lets "Missed call" replace it; a `call-ended` after someone answered has an empty `title` and `message`, so nothing is drawn and the app clears the ring.
- A VoIP push must be reported to CallKit. The app ends the matching call on `call-ended`, or reports one and ends it at once if none is showing.
- Offline outbox: the app queues sends, reactions, edits, deletes and punches while offline and replays them in order. A message send may carry `client_id` (8–64 of `A-Za-z0-9_-`, unique per sender); a resend returns the first copy with 200 and `replayed: true` and publishes nothing. A reaction may carry `on: true|false` to set instead of toggle. A punch may carry `client_id` and `age_seconds` (how long ago it was pressed, by the phone's own clock, so a wrong phone clock cancels out): over 120 seconds dates the punch that far back (at most 12 hours, never before the day's last punch); a resend with a known `client_id` returns the day before any of that is checked; a workspace with `location_restricted` on refuses every late punch, breaks included, with `errors.network` (presence can only be checked live). Deleting an already deleted message is 422, which the app counts as done.
- A missing APNs or FCM key skips that push, like a missing `ABLY_KEY`. Dead tokens (Expo `DeviceNotRegistered`, APNs 410/`BadDeviceToken`, FCM `UNREGISTERED`) are deleted.

## Permissions

`App\Support\Permissions` lists what a member can be given: `attendance.view`, `attendance.export`, `attendance.correct`, `attendance.setup`, `timesheets.manage`, `schedule.manage`, `leave.manage`, `people.invite`, `people.remove`, `employees.view`, `employees.edit`, `employees.documents`, `payroll.view`, `payroll.manage`, `payroll.approve`, `payroll.export`, `payroll.setup`, `payroll.requests`, `payroll.deductions`, `assets.view`, `assets.manage`, `assets.assign`, `assets.passes`, `assets.prices`, `assets.setup`, `supplies.view`, `supplies.pay`, `supplies.issue`, `supplies.setup`, `hr.dashboard`, `hr.letters`, `hr.offboarding`, `hr.setup`, `chat.moderate`, `workspace.manage`. The words people see are in `resources/js/lib/permissions.js`; change both together (`PermissionsTest` compares them).

- The Access page (`AccessView.vue`) is where the owner gives and takes them: by person, or by permission to see who can do a thing. `PRESETS` in `lib/permissions.js` are sets to start from (HR, Accountant, Storekeeper, Security desk). They fill in the switches and are stored nowhere: a changed preset changes nobody.

- `workspace_members.permissions` (JSON) holds only what was given. Owners have all of them without it, and admins all but `Permissions::OWNER_GIVES` (payroll), which the owner can give to an admin too. `PUT /members/{user}/permissions` replaces the list; owner only, for members and admins, written to the audit log. For an admin anything outside `OWNER_GIVES` is a 422.
- `attendance.export` and `attendance.correct` bring `attendance.view`; `employees.edit` and `employees.documents` bring `employees.view`; every payroll permission but `payroll.requests` and `payroll.deductions` brings `payroll.view`; every assets permission but `assets.setup` brings `assets.view`; `supplies.pay` and `supplies.issue` bring `supplies.view`; `hr.letters` and `hr.offboarding` bring `employees.view`. A role change clears the list, so an old set never comes back.
- `payroll.deductions` is not in `OWNER_GIVES`, so admins have it: it shows one deduction to decide on, with its days and reason, and no salary.
- `leave.manage` opens leave types and quotas. It does not choose approvers (owner and admins do) and does not show other people's requests.
- The assistant's settings are for the owner and admins (`requireManager`) and are not a permission: they decide where the company's data goes and what it pays.
- Billing, roles, permissions, offices and tokens, the place rule, and the Ably key stay with the owner. The audit log stays with owner and admin.
- Someone given `people.invite` can invite members only and never sees an admin's invite: its link would make them an admin. Someone given `people.remove` cannot remove anyone who has extra access.
- Someone who owns two workspaces can add a person from one to the other without an invite (People → Add from another workspace): `GET /members/elsewhere` lists the people of the owner's other workspaces who are not here, with their role and extra access there, and `POST /members` (`user_id`, `role` admin|member, `permissions`) adds one at once. Owner of both only; anyone else needs an invite. The role and access are copied once and then separate. It closes a pending invite for that email, is in the audit log as `member.added`, and announces `keys.needed` so the people already there hand over the channel keys. The person keeps their account and finds the workspace in their switcher, which asks `GET /workspaces` each time it opens.
- `GET /workspaces/{slug}` returns the viewer's own `permissions`; `GET /members` returns them as `viewer`, which the client polls so a change reaches an open tab. Other people's `permissions` are sent to owners and admins only.

### Without access, but still a member

- `DELETE|PUT /members/{user}/access` closes the workspace for someone and opens it again (`workspace_members.access_revoked_at`), and `POST /members/{user}/password-reset` resets their password. All three are for whoever could remove that person (`MemberController::managed`), never for oneself or the owner. They are in the person's details on People, and in the audit log.
- Nothing is deleted: channels, history, attendance, leave, pay, assets and the attendance machine stay as they are, and they are still counted and paid. Removing them is still possible.
- `EnsureWorkspaceMember` refuses them with a 403. `User::workspaces()` is only what opens for the person; `allWorkspaces()` has the closed ones too. `Workspace::members()` has everyone. A new check of who may read or be told something adds `WorkspaceMember::withAccess()`.
- They get no push, no live pass and no new channel keys, cannot be called, and nothing waits for them to approve. As after a removal, an Ably pass that is already open lasts until it runs out.
- `/me` has `revoked_workspaces` (names), which `RedirectHome.vue` shows. An open tab finds out from `GET /members` (`smack-shut-out` in `Shell.vue`). `access_revoked` in the member list is only for people with `people.remove`.
- A reset emails the link to the person and never shows it to whoever asked: with it they could sign in as that person. An account that is only in this workspace is signed out everywhere and its old password stops working, after the email went out. One that is also in another workspace only gets the link.

## Employee records

`EmployeeController` keeps what a workspace knows about each person: `employee_records` (one per workspace and person; the fields are in `EmployeeRecord::FIELDS` and, with their labels, in `resources/js/lib/employees.js`) and `employee_documents`.

- Page: `/w/:slug/members/:person`, where `:person` is the `ref` from `GET /members`. `/members?view=table` is the directory with the work columns, for `employees.view`.
- ID, passport and visa numbers and the home address are encrypted columns. They are never in the directory (`GET /employees`), and the audit log names the fields that changed, not their values.
- Name, job title and photo are on the account, so they can be changed only when the person is in this workspace alone (`can.edit_account`). The sign-in email is never changed here.
- Everyone reads their own details, without documents, and has them in `/me/export`. They also change their name, job title, photo and `EmployeeRecord::OWN_FIELDS` (contact, emergency contact, gender, marital status, nationality, and ID, passport and visa numbers with their expiry dates). The rest (work terms, legal name, date of birth) needs `employees.edit`; a request with one of those is a 403. `can.fields` lists what the viewer may change, and the page follows it.
- Documents: in the company's bucket under `employees/{workspace}/{user}` (see "Files"), plain like attachments, up to 10 MB, types in `EmployeeDocument::TYPES`. They are served by that list, never by the upload's own type, with `no-store`, and each opening is logged.
- Anyone may add a copy of their own passport, ID or visa (`EmployeeDocument::OWN_CATEGORIES`), without `employees.documents`. They cannot see, open or delete it afterwards. `can.add_documents` lists the categories the viewer may add for this person.
- "Fill in from a document" (`DocumentScan.vue`) reads a passport, ID or visa on the device and puts the details in the form; nothing is saved until the person saves. The file goes to the server only when "Keep a copy" is on. Tesseract and its data (some 7 MB, once) and PDF.js come from the build, not from a CDN.
- `lib/identity.js` turns the text into details: the machine-readable rows of ICAO 9303 first (any country), printed English labels second. A number is `sure` only when it and both dates pass their check digits; everything else is shown with "Check this". `lib/scanPage.js` is how a page is looked at (straighten, turn, read the rows once more), `lib/scan.js` opens the files.
- Removing someone from the workspace hides their record and keeps it, with the day (`left_on`); it is back if they rejoin. While offboarding is on, whoever has `employees.view` opens it again as a former employee (`People::opensFormer`): details and documents, never the account. Deleting the account deletes the record and the files.

## Attendance

Punch actions: `check_in`, `break_in`, `break_out`, `check_out`. Checkout writes the day's hours into Timesheets. Schedule defaults: Mon–Fri, 09:00–17:00, workspace timezone. Holidays can repeat yearly. Logic: `AttendanceService`, `AttendanceCalculator`, `ScheduleInspector`.

Special hours (`special_hours`, `SpecialHours.vue` on the Schedule page, `POST|PUT|DELETE /special-hours`, needs `schedule.manage`) are office hours between two dates, such as shorter ones in Ramadan. Two never overlap, and they apply to the whole workspace. The working week and holidays stay as they are.

- `Workspace::hoursOn($date)` says which hours a date has; `windowMinutes`, `standardDayMinutes` and `machineDayMinutes` take a date too. Without a date they are the normal hours.
- Late, early, overtime, leave, expected hours and the attendance machine's end of day all follow the hours of the day itself. A change also reaches days that were already worked: `outside_hours` is set again and machine days are rebuilt.
- `GET /workspaces/{slug}` gives today's hours, with `hours_name` while special ones apply. `GET /schedule` gives the normal ones, `special_hours`, and today's in `today`.
- Pay: a month's salary stays the same and an hour keeps its normal worth. Past the shorter day is overtime. Paid days off of someone paid by the hour count the hours of that date.

Office presence (`OfficePresence`, set on the Schedule page, owner only):

- `location_restricted` turns the rule on for all four punches. `location_mode` says what counts: `location` (inside the radius), `network` (an approved public IP), `either`, or `both`. Offices from before the modes are `both`.
- `location_guards_login` also asks for it at sign-in, on the web and at `/api/mobile/*`: login, and an invite accepted with a new account. A password reset away from the office changes the password but does not sign in. The owner is never held back, so a changed office IP cannot lock everyone out. Sessions already open stay open. Someone in two guarded offices can sign in from either. Someone whose own office is `machine` is not asked by that workspace (a new account joins the first office); `both` offices keep the rule. So while sign-in is guarded, only the owner can move someone into a `machine` office.
- The access dialog and the banner mention location only when `office.needsLocation`: the rule is on, its mode uses a position, and the person punches in the app.
- A browser cannot read a Wi-Fi name, so "office Wi-Fi" is the public IP. For IPv6 the approved entry is the /64.
- The request goes out without coordinates first. A 422 with `errors.location` means "send `latitude`, `longitude`, `accuracy`"; `lib/place.js` then asks the device and sends again. The mobile app must do the same for breaks and sign-in.

Attendance machines (`MachineAttendance`, set in Settings → Attendance):

- The SmackChat Connector, a Windows app in its own repository (`SmackChat-Connector`), reads BioTime 8.5 on the office network and calls `/api/connector/*`. Its `docs/api.md` is the contract; change both sides together. This server never calls the office.
- `offices.attendance_type`: `app` (buttons), `machine` (the buttons are refused with 422), `both`. Someone with no `workspace_members.office_id` is in the workspace's first office. Every workspace has at least one office.
- An office token (`ConnectorTokens`) is a JWT with no `exp`. `jti` is looked up on every call, so cancelling works at once. It locks to the first computer that uses it and opens only `/api/connector/*`. The signing key is drawn from `APP_KEY`: changing `APP_KEY` cancels every office token.
- The break allowance shortens the standard day, but a machine often records only the way in and out. On a day with machine punches (`AttendanceDay::fromMachine`) only the break that was recorded is taken off the standard day, up to the allowance (`Workspace::machineDayMinutes`). Otherwise lunch would count as overtime. Days made with the buttons alone keep the allowance. It is worked out on read, so it holds for old days too.
- `attendance_punches` keeps every original punch and is never edited. `MachineAttendance::rebuild` works a day out from all its punches each time, so arrival order does not matter. While a day runs, punches alternate in and out and `completed` with `provisional: true` only means "out right now". After the cutoff (04:00, `attendance_cutoff_minutes`) the first is the check-in and the last that counted the check-out, and `smackchat:close-days` posts it to Timesheets once. Breaks count only when the machine recorded a break.
- Once the office's working hours have ended (`work_end`, on a day the office is open) a punch is always a check-out, never a way back in. Another within 5 minutes of being out changes nothing; a later one moves the check-out to its own time, so the time between is worked. The cutoff then settles the same hours the day showed. On a day off there is no end of day and punches go on alternating.
- The Attendance page loads what it shows: `GET attendance?month=&user_id=` one person's month, `attendance/summary` (per person, per date, totals) for Everyone and Team, `attendance/ledger` one page of days. Ledger, summary and export take the same filters: `from` and `to` (a year at most) or `month`, `people[]`, `status`. Without `attendance.view` all of them answer with the viewer's own days, whoever is asked for. `attendance/former` names people who left and still have days.
- There are two exports, both Excel and both for `attendance.export`. `GET attendance/export` is SmackChat's own (`AttendanceWorkbook`): the days as SmackChat worked them out. Sheets: Summary (one row a person), Attendance (one row a day), Calendar (people against dates, for 62 days or fewer), Timeline (every event that counted, and where it was recorded), Leave, Absences, Guide. With a status chosen only Attendance, Timeline and Guide are made. It holds 5,000 days at most, a whole month always. The first 14 columns of Attendance and the first 7 of Summary stay where they are, because companies have payroll sheets that read them: add columns after them. Employee numbers and departments are in it only for someone who also has `employees.view`.
- `GET attendance/export/machine` is the machines' own (`MachineWorkbook`): every row of `attendance_punches` for the same dates and people (a status is not used), with nothing worked out. Sheets: Punches, First and last, Employees, Guide. People the machines know and SmackChat does not are in it when nobody is chosen. 100,000 punches at most; 422 when there are none. It has what the connector has sent: this server cannot ask BioTime. The app offers it when `workspace.attendance.has_machines` (an office has ever had a connector); otherwise the page has one Export Excel button.
- "Absent" is only in the export: a working day before today with no attendance day and no full day of leave, counted from the day the person joined (or their first day in the file) and never for someone who left. "Late by" and "left early by" are minutes against the office hours, on a working day without leave.
- Both files are written with `App\Support\XlsxFile`, a row at a time, so a long period does not need the memory PhpSpreadsheet does. PhpSpreadsheet is only used by tests now, to read the files back.
- `GET attendance?month=` lists days without coordinates, IPs, `events`, `version`, `office_id` or `standard_day_minutes`; `GET attendance/days/{day}` has one day in full. `mine=1` gives only the viewer's own days: use it wherever the team is not shown, as Today does.
- `GET attendance/days/{day}/touches` lists every punch of a day with `counted`: the event it became (`check_in`, `check_out`, `break_in`, `break_out`) or null when it changed nothing. It is for the person's own day and for `attendance.view`; the day card shows it.
- While someone is in on machine punches alone (`source: machine`, `open` or `on_break`), `hours_pending` is true and the hours are as of the connector's last healthy heartbeat (`attendance_connectors.synced_at`), because the check-out can arrive late. Clients show the same card with that figure standing still: no running clock.
- One punch all day is `missing_checkout` with zero hours. Hours are never guessed. A manager corrects it (`PUT attendance/days/{day}`), and a corrected day is never rebuilt.
- History builds days only up to the import's `until`, posts and notifies nothing, and marks a day SmackChat already had as `needs_review`.
- `events()` on a day leaves out superseded events; `allEvents()` has them all.
- A connector that has not called for 10 minutes is `silent`: Settings → Attendance shows "Not connected" and what to check. It is never mailed, because an office computer can drop out many times a day.
- `offices` → `terminals[].online` comes from the machine's `last_activity_at` in the heartbeat. It is null while the connector is quiet: then nobody knows.
- The workspace event `attendance.changed` reaches every member, so it carries no data. Managers reload the floor on it.

### Changing who can use a machine

`BiotimeCommands` blocks, brings back, adds and moves people. It writes `biotime_commands`; the connector collects them (`POST connector/commands/claim`, every 30 seconds), makes them in BioTime and answers (`…/{id}/result`). Off until someone at the office presses "Let SmackChat change BioTime" in the connector (`attendance_connectors.changes_allowed`, from the heartbeat; an older connector does not say, which is a no).

- A machine knows the people in its BioTime area. So blocking is moving someone to the area "Not Authorized", which must have no machine, and bringing back is giving them the areas they had (`attendance_identities.blocked_areas`). BioTime 8.5 has no reinstate or resync call, and refused its resign call when this was built (December 2026). Only create and `adjust_area` are used.
- Leaving the workspace in any way blocks: removed (`DELETE /members/{user}`, `block_on_machine` false to leave the machine alone; the answer has `machine`: `blocked`, `by_hand` or `none`), left, or account deleted. `former_user_id` remembers who it was, so rejoining matches them again and brings them back.
- `DELETE|PUT /attendance/employees/{identity}/machine` takes one BioTime employee off the machines and puts them back, matched to someone or not (Settings → Attendance → Machine employees). Nobody leaves the workspace by it. Such a block has `only_machine` in its payload, and rejoining does not undo it: only putting them back does.
- A change is handed out again when no answer comes in 5 minutes, one at a time for each employee, oldest first. So the connector looks before it acts, and an answer counts once.
- `blocked_at` is set when BioTime has done it. Say "Blocked in BioTime", never "blocked on the machine": one that is offline may not know yet. A punch more than 10 minutes after the block mails the owner once, and so does a block that failed or waited an hour (`smackchat:check-connectors`).
- `GET|POST /members/{user}/machine`, `PUT …/machine/offices`, `DELETE|PUT /attendance/employees/{identity}/machine` and `POST /attendance/changes/{id}/retry` need `attendance.setup`. Someone with only `people.remove` gets just what removing will do.
- Names and departments go to BioTime once, when someone is added. Neither side overwrites the other after that.

## Leave

Types and quotas are set in Settings → Leave (`LeaveSettingsController`); asking and deciding are on the Leave page (`LeaveController`). `LeaveService` owns the changes.

- Amounts are stored as whole half days (`units`, 2 = a day). The API speaks days.
- A type counts `working` days (weekends and holidays inside a request are free) or `calendar` days. Quota null is no limit; 0 is leave that is always unpaid.
- The leave year is the calendar year. Balances are worked out on read by `LeaveLedger` from `leave_quotas` and `leave_days`; nothing is stored and nothing rolls over on 1 January. `leave_quotas` holds what applies from a year on, for everyone (`scope_key` 0) or one person, so a change this year leaves earlier years alone.
- Unused days carry over up to the type's limit, starting with those of its `first_year` (or the year the person joined).
- Full days inside the quota are paid. Days past it are unpaid unless the approver sends `pay_over_quota`, and the balance then goes below zero. For half a day the approver always says `paid` or not. `decide` carries the `over_days` the approver saw; if that changed it answers 409.
- Approver: the person's own, else the workspace's, else the owner. It is looked up each time, so a request never waits on someone who left. The owner can always decide, and is the only one who can decide their own.
- `leave_days` has one row per approved day. Attendance never stores leave: `LeaveCalendar` is asked each time, so approving old leave or cancelling needs no repair. A full day makes the day off (work is overtime); half a day halves `standard_day_minutes`. The month endpoint sends `leave` beside `rows`, because a day off has no attendance row.
- A holiday added later gives the day back on `working` types, or covers an unpaid day of the same request. Removing a holiday or changing the working week does not charge anyone.
- Everyone sees what they have left on the Leave page, on Today and in the request form (`GET /leave/balances`, `available_days` of `POST /leave/preview`). Always their own: neither takes a person.
- Cancelling returns the days to the balance. It does not turn another request's unpaid days into paid ones: cancel and approve that one again.
- The person can cancel until the leave starts; after that whoever decides can.
- Everyone sees who is away, the type and the dates. The reason and the note are for the person, their approver, the owner and admins. Whether a day was paid is also shown to people given `attendance.view` or `attendance.export`, who do the payroll. Reason and note are encrypted, and never in the audit log or a push; a push does not name the type either.
- Leaving the workspace cancels what has not started and keeps the past. Leave is never pruned: carry-over depends on it.

## Payroll

`PayrollSettingsController`, `PayslipDesignController`, `PayTermsController`, `PayrollController`, `PayRequestsController` and `MyPayController`, under `/workspaces/{slug}/payroll`. All but `GET|PUT settings` is a 404 while it is off. No country is built in: the company enters its own taxes, contributions and rates. SmackChat never moves money; it makes the payment list and notes what was paid.

- An amount is a whole number of the currency's smallest unit everywhere, in the API too (`app/Support/Money.php`, `lib/payroll.js`: 0, 2 or 3 decimals). Every amount, bank detail, reason and note is an encrypted column, so totals are added up in PHP.
- `PayrollCalculator` works out one payslip from what it is given and knows no database. Order: basic pay and time not worked, earnings, deductions before tax, tax and deductions after it, expenses, loans. A salary and a fixed item are per month; a shorter period gets its share (`PayPeriods::share`).
- `pay_terms` is what someone earns from a date on. A raise is a new row, and a change inside a period splits it. `items` holds their own amounts of pay items (`pay_items`), or `off`.
- Who is in a regular payroll: members whose newest terms are on its schedule. Attendance and leave are read for the same dates (`AttendanceTally`, which the attendance export uses too). A day that is still open counts no hours.
- A past period can be worked out at any time, for example to compare SmackChat with payrolls made by hand. `due[].past` in `GET runs` has the periods of the last year without a payroll, with how many people had a salary then (`PayrollService::pastPeriods`); `POST runs` takes any day of an older one. It counts the terms, attendance and leave of its own dates. With no payroll yet, `due` is the period that ended last.
- States: `draft`, `submitted`, `approved`, `paid`, and `cancelled` before anything is paid (`PayrollService`). Each change locks the company's `payroll_settings` row. `submit` works everything out once more, and answers 409 when a figure changed or `version` is not the one that was seen. `approve` takes `version` too.
- Whoever submitted cannot approve, unless `one_person` is on. The owner always can.
- `payrolls.frozen` keeps the rules and items a payroll was worked out with, `rates` its exchange rates (typed in, never fetched), and `payslips.account` the bank details as they were submitted. Approved figures are never worked out again. When attendance, leave or terms of the last payroll changed since, `GET runs/{ref}/corrections` suggests the difference for the next draft; a person adds it.
- A deduction line has `days`, the dates it is for (`late` and `early` with minutes, `absence` and `unpaid-leave` with half days). What is added by hand can have a day (`happened_on`). Payslips from before do not have `days`. Never print them as running text: on the screen a line says "20 days · 13h 2m" and opens into `DayGrid.vue`, and the PDF has the calendar, or a table when there are more than three and no calendar (`PayslipWords`).
- Taking less, or removing a deduction, needs someone else's approval (`Deductions`). While it is a draft, whoever has `payroll.manage` asks: `POST runs/{ref}/slips/{id}/agree` (`version`, `line`, `amount` below what it was worked out as, `reason`; `remove: true` for one that was added by hand; `amount: null` takes all of it again). It works for time not worked, fixed deductions, what was added by hand and loan installments (what is not taken stays on the loan), and not for a tax or a contribution by percentage. `DELETE …/entries/{id}` is refused for a deduction.
- All of it is taken until it is approved, and the payroll cannot be submitted while one waits (`deduction_waiting`). `POST deductions/{id}/decide` (`approve`, `was` as it was on the screen, `note`) is for `payroll.deductions`: the owner, admins, and whoever the owner gave it to. Nobody but the owner decides on what they asked for or on their own pay, also when `one_person` is on. What the owner changes counts at once, and so does taking more than is taken now, but not the same again. An approval lets go of a fixed amount, `was` less `amount` of its row: when the deduction grows later, the rest is taken. `entry-{id}` with `remove` also means one entry of a pay item by the unit, which is only a part of its line (`Deductions::lineOf`). `POST runs/{ref}/deductions/{id}/withdraw` takes a request back; cancelling the payroll does too, and submitting it does for people who were left out.
- `payroll_adjustments` gets a row for each request (`waiting`, `approved`, `declined`, `withdrawn`), decided on once: the newest approved one of a line counts, `slips[].agreed` is the history. The line carries `agreed` (`was`, `reason`, `on`), which the person sees on the payslip, without who asked or approved. Whoever approves the payroll sees it as a change, a removed one too, and `agreed_changed` when the deduction moved since. `GET people/{user}` has `deductions`, what was taken or removed in finished payrolls.
- A draft reserves what it takes: `pay_loan_payments` rows and `expense_claims.payslip_id`. Two open drafts cannot take the same installment, and cancelling or leaving someone out gives it back. An installment never takes net pay below zero.
- `detail()` in `PayrollPresenter` lists problems (`blocks` stops submitting) and what is not like the person's last payslip, with who changed it and whether that was themself.
- A payslip is shown to its person when `payrolls.released_at` is set: on approval, on payday (`smackchat:show-payslips`, hourly) or once paid, by `show_payslips`. A held one is not. Reopening hides it again.
- A final settlement (`kind: settlement`) starts after the last payroll that has the person, ends on their last day, and adds unused leave, end-of-service pay by the company's own steps, and what is left of loans. It works for someone who already left the workspace.
- Loans and expenses: asked for by everyone, decided with `payroll.requests`, which shows no salaries. Only the owner decides on their own.
- People never change their own bank details. Whoever has `payroll.manage` sees and changes them; others with `payroll.view` get the last four characters.
- A company can put payslips on its own letterhead (`payslip_designs`, `PayslipDesign`, Settings → Payroll → Payslip design, `/payroll/designs`, needs `payroll.setup`). The browser makes a picture of a PDF's first page; `Letterhead` stores it as a JPEG and measures the empty part of the page and its main colour. A design is only margins, colour, font, look, title side and whether to print the company name (`PayslipDesign::changed` checks them all). One is in use at most, one waits beside it, and nothing changes on a payslip before `POST …/use`. Payslips that are opened again are on the letterhead of now.
- `POST …/designs/{id}/ask` lets the company's own AI (the provider and key of Tock) choose the design. `PayslipDesigner` sends the letterhead, the measurements and what the person typed, or no picture when the model has no `sees` in `config/smackchat.php`. It cannot go below the measured margins, writes nothing on the page, and counts as one of the person's daily messages.
- The payslip (`PayslipPdf`, `payslip.blade.php` and its parts in `views/payslip/`) has the net pay on the company's colour (`Paper::accent`, darker), a bar of where the money went (`bar`), what was earned beside what came off (`sides`: the first total less the second is the net pay), and the period as a calendar with the late, early, absent and unpaid days (`PayslipCalendar`; none for more than six weeks or without such a day, then a table). A side that gets too high (`SIDE_BY_SIDE`) stands under the other one, or it could not go on on the next page. On a letterhead the head is quiet and follows the design. A logo with its own background stands on the colour as it is, any other on white.
- The PDF is made by dompdf each time and never kept. It shows only the last four characters of the account number, and says so while the payroll is not approved. Text is in Helvetica, or whole in DejaVu Sans when Helvetica lacks a letter. Arabic letters are not joined and Chinese and Japanese ones are missing.
- Payroll is never pruned. Leaving the workspace keeps all of it. Deleting an account deletes terms, bank details, loans, expenses and receipts; finished payslips stay, with the name (`payslips.name`) and no `user_id`.

## Assets

`AssetController` and `GatePassController`, under `/workspaces/{slug}/assets` and `/gate-passes`. Off until someone with `assets.setup` turns it on (`asset_settings`, `GET|PUT /assets/settings`, Settings → Assets). While it is off everything but the settings is a 404, `GET /members/{user}/assets` is an empty list, nobody is reminded, and nothing is deleted. The menu shows it to people with `assets.view`, and to others while they have something. `AssetService` changes who has an asset, `GatePasses` lets it out and back in; each change locks the workspace row (`AssetService::locked`).

- Permissions, each for its own part: `assets.view` reads assets and gate passes, the PDF included; `assets.manage` adds and edits, settles problems, retires and deletes; `assets.assign` gives and takes back; `assets.passes` makes and receives gate passes; `assets.prices` sees and enters prices, repair costs and invoices. Someone with `assets.passes` alone can give an asset back only to whoever had it, or put it into stock. A request with a price from someone without `assets.prices` is a 403, so they cannot overwrite what they do not see; send neither `price` nor `currency`.
- `assets.status` is `stock`, `in_use`, `out` (on an open gate pass) or `retired` (`sold`, `scrapped`, `lost`, `other`). Nobody sets it by hand: giving, taking back, a gate pass and retiring do.
- `user_id` and `holder_name` are who has it. They stay while it is out, so it goes back to them. The name is kept beside the account: someone who left, or deleted their account, still has to return it (`Asset::toReturn`). Removing a person is never blocked by it; the dialog lists what they have (`GET /members/{user}/assets`).
- `asset_events` is the history. Rows are added, never changed. `happened_on` is the day a person gave, today or earlier. A follow-up on a gate pass is an event of type `note` without an asset.
- A gate pass (`GP-0001`, counted for each workspace) has a reason: `repair`, `transfer` (to another office), `home`, `sold`, `scrapped`, `other`. `GatePass::comesBack` says which come back; whoever makes an `other` one chooses. What does not come back is retired at once and the pass is closed.
- There is no separate repair: it is a gate pass with that reason. `POST …/receive` takes some or all of the items with an `outcome` (`fixed` or `not_fixed` for a repair, else `back`; `sold`, `scrapped`, `lost` for what stays away), who gets each (`user_id`, or null for stock) and what the repair cost. The pass closes with the last item. `not_fixed` keeps the problem on the asset.
- `POST …/cancel` is for a pass made by mistake, while nothing of it came back: everything goes back to who had it.
- The person who has an asset can report a problem, with a photo. `assets.problem` is the open one; it is cleared by a repair that worked or by "Solved".
- `smackchat:remind-gate-passes` (hourly) pushes once for each promised date, from 8 in the morning of the day after. A new date is a new reminder.
- The count in the menu (`assets.waiting` in `GET /workspaces/{slug}` and `GET /members`) is open problems (`assets.manage`), things to be returned by people who left (`assets.assign`), and late gate passes (`assets.passes`). The pushes go to the same people.
- Prices are whole numbers of the currency's smallest unit (`Money`), with the currency beside them, and not encrypted: they say nothing about a person. Without `assets.prices` they are null and invoices are not listed. `AssetPresenter::mine` is everything someone without `assets.view` gets, of their own assets.
- Files: `asset_files`, `photo` (its holder sees it too) or `paper` (an invoice, for `assets.prices` only), 10 MB, `assets/{workspace}/{asset}` in the company's bucket.
- The gate pass PDF (`GatePassPdf`, `gate-pass.blade.php`) is made each time and never kept. It has lines to sign for the issuer, the carrier and security, and no prices. `Paper` is what it shares with the payslip.
- An asset can be deleted only while it has no history. Assets are never pruned.

## Approvals and notifications

- `GET /workspaces/{slug}/approvals` (`?show=waiting|decided`) → `items` of `{key, kind, at, data}`. Kinds: `leave`, `loan`, `expense`, `deduction`, `payroll`, `supplies`, `letter`. `Approvals` only gathers: who may decide, and what a row shows, come from the service and presenter of each kind, and each is decided through its own address. A new kind of request goes in there, in `lib/approvals.js`, and nowhere else as a list "waiting for you".
- Approved supplies that need money or have to be issued are in the same list, as a next step (`isStep`).
- `decided` is the last 50 that the viewer decided, of kinds they may still see.
- `GET /members` has `approvals` (`shown`, `waiting`) for the menu and `notices` (`unread`, `latest`) for the bell, so an open tab without Ably finds out within a minute. `leave_to_decide` and `payroll.waiting` are still there for the mobile app.
- Everything a person is told, apart from messages and calls, goes through `Notices::send`: a row in `notices` for the bell, the event `notice` on the person's own Ably channel (`shiftChannel`, which nobody else may open), and a push. The words are those of `PushPayloads`, so a notice never has an amount, a reason or a note. `web_url` is where the browser goes when that is not the `url` of the phone app: requests to decide on open `/approvals`.
- A notice replaces an unread one with the same `tag` for the same person. `Notices::settled` marks a tag as read for everyone once a request was decided or taken back. Opening the page of a notice reads it.
- `GET /notices`, `POST /notices/read` (`ids`, or all). They are deleted after 60 days.
- The browser says a new one with a pop-up while the window has focus, and with a system notification otherwise (`onNotice` in `Shell.vue`).

## Supplies

`SupplyRequestController` and `SupplySettingsController`, under `/workspaces/{slug}/supplies`. The digital version of the paper "Internal Office Supplies Request Form". Off until someone with `supplies.setup` turns it on (`supply_settings`, Settings → Supplies). While it is off everything but the settings is a 404 and nothing is deleted. `SupplyRequests` has both who may do a step and the steps; each change locks the workspace row and checks the state again (409 when it changed).

- States: `pending`, `approved`, `issued`, `received`, or `rejected` or `cancelled`. A request is not edited after it was sent, so the approver decides on what they read. "Request again" fills a new form from an old one.
- Approver: `supply_settings.approver_id`, chosen by the owner only, else the owner. It is looked up each time, so nothing waits on someone who left. The owner can always decide, and is the only one who can decide their own.
- The digital signature is typed, not drawn: `decider_name`, `decider_title`, `decided_at` and `approval_code`, kept as they were at the approval. The page and the PDF show them in a box. Searching for the code finds the request it belongs to, which is how a printed form is checked.
- After the approval, in either order: `POST …/release` (`supplies.pay`, the cashier: amount and currency; `correct: true` puts a wrong amount right, which the audit log records; money may also follow after the items were received) and `POST …/issue` (`supplies.issue`). Then the person who asked confirms with `…/receive`; when they have left, whoever issues closes it. `supply_settings.cashier` off skips the money.
- The person can cancel until the approval, and they or the approver after it, while no money was released and nothing was issued. Leaving the company cancels what is pending, and an approver who left has to be chosen again.
- Everyone sees their own requests. `supplies.view` and the approver see all of them, with the amounts. For anyone else a request is a 404.
- `number` is `prefix` + `next_number` (`WSSGTR/IOSRF/23`), stored on the request as it was given. A number that is taken is skipped.
- `usual_items` is the list people add from with one press (`SupplySetting::USUAL_ITEMS` until the company writes its own). They can type anything else.
- Department and employee ID come from the employee record. The person can write another department on the form; it does not change the record. The employee ID is on the form for whoever sees the request.
- The PDF (`SupplyRequestPdf`, `supply-request.blade.php`) is made each time and never kept. It says "Not approved yet", "Declined" or "Cancelled" in large letters, and what has not happened is a line to fill in by hand. `AmountInWords` writes the amount.
- Deciding, paying and issuing are on the Approvals page and on the request itself, not on the Supplies page. `supplies.waiting` in `GET /workspaces/{slug}` and `GET /members` is the person's own issued items to confirm.

## HR management

`HrSettingsController`, `HrController`, `DepartureController` and `LetterController`, under `/workspaces/{slug}/hr`. `hr_settings` has `enabled` and `features` (`HrSetting::FEATURES`: `dashboard`, `reminders`, `letters`, `offboarding`, `gratuity`). A part works only while both are on; otherwise its addresses are a 404 and nobody is reminded. Turning anything off deletes nothing. `hr` in `GET /workspaces/{slug}` and `GET /members` has the parts that work now: `gratuity` is left out while Payroll is off.

- Dashboard (`Overview`, `hr.dashboard`): figures only, no names. Today has a mark for each person by department (in, on leave, not in), and `ahead` is the next thirteen weeks with one row for each kind of date. What needs another permission (`attendance.view`, `employees.view`, `payroll.view`, `hr.letters`, `hr.offboarding`) is null without it.
- Expiries (`Expiries`): the dates in `EmployeeRecord::EXPIRIES`, a probation that is not over, and documents with a date, of people who work here. The list needs `employees.view`, and documents are in it only with `employees.documents`. A document that says the same as the record, or was renewed there since, is left out.
- `smackchat:remind-expiries` (hourly) tells from 8 in the morning of the company, `remind_days` before (90, 60 and 30 at first) and on the day itself. `expiry_reminders` remembers each step, so it is told once, only the closest step is told, and a new date starts again. It goes to people with `employees.edit` or `employees.documents`, and with `remind_people` to the person for their own ID, passport and visa.
- Letters (`Letters`, `LetterText`, `LetterPdf`): `letter_templates` have places such as `{name}` (`LetterText::PLACES`, the same list in `lib/hr.js`). In a template a detail of the person is `{start_date}` and something to ask of whoever writes is `[What happened]`; nobody sees either: `LetterEditor.vue` shows a name, and `LetterWrite.vue` asks for what is missing in fields (`lib/letters.js`). People ask for the ones with `on_request`; `hr.letters` writes, issues or declines. `POST /letters/draft` gives the text, what is known of the person, the table of details (`facts`) and the template's `prompt` for the AI, filled in, and saves nothing. `POST /letters/preview` is the page as it prints while it is written. `letters.page` keeps the table, whom it is to and who signs too. The words of a letter are kept as they were issued, encrypted, with number, signer and code; the PDF is made each time, on the letterhead of the payslips when there is one. A wrong letter is withdrawn (`cancel`), never changed. A letter whose template says pay, or in which someone who sees pay wrote it, is only for writers with `payroll.view`. Only the owner writes their own. `shared: false` hides one from the person it is about, `/me/export` included.
- AI for letters (`LetterAi.vue`, in the letter dialog and in a template): Tock or the AI on the device writes a text or changes it (`LETTER_ACTIONS`), and the person can take it back. `POST /letters/assist` (`LetterWriter`) asks the company's own provider. `LetterText::mask` first takes out who it is about: what a template has a place for becomes that place, first names, contacts and the like become `{detail_1}`, and they are put back afterwards. It saves nothing and counts as one of the person's daily messages. On the device (`writeLetterLocally` in `ai.js`) names, dates and figures are held back from the model, and `lostIn` names the ones that are missing after it.
- Letters are printed in one of three looks (`HrSetting::LOOKS`, `letter_look`), with a sample at `GET /letters/sample?look=`. The code at the foot is found with `?q=` in `GET /letters?of=all`.
- Papers (`Paper`, `resources/views/paper/`): letters, the gate pass and the supplies form share a style and a head with the logo, or the first letter of the name, and `workspaces.paper_details` (address, phone, email, website, licence number; Settings → Workspace, `PUT /workspaces/{slug}/paper`, `workspace.manage`). `Paper::accent` is the company's colour: that of its payslip letterhead, else the one there is most of in its logo, else ours.
- Offboarding (`Departures`, `hr.offboarding`): one open `departures` row for each person, with the notice, the last day, the end of employment and the visa cancellation each apart, and a checklist copied from the settings. The dates can still be changed once it is finished. It does not take away access and pays nothing: the page leads to People and to the final settlement. Nobody finds their own departure there. Coming back to the workspace sets them to `returned`.
- Former employees (`People::former`) are accounts that are not members any more and of whom the company keeps something. `People::leftOn` says when they left.
- Gratuity (`LeavingEstimate`, needs `payroll.view`): `PayrollBuilder::imagined` runs the payslip calculator on a whole month with `leaving`, so the estimate is what a final settlement pays for the same day. The steps are the company's own in Payroll. Without a start date the day they joined counts, and the page says so.

## Assistant

A chatbot for everyone in the company (`app/Services/Assistant/`). The rules are in `Rules.md`.

- People see the name Tock: `ASSISTANT` in `resources/js/lib/assistant.js` and `smackchat.assistant.name`, changed together. Code, addresses, tables and the audit log say `assistant`.
- Its mark is `TockMark.vue`: our logo's bubble turned around, with the marks of the clock for eyes, which become its hands while it is thinking. In one colour, where an icon class goes, it is `tock-icon`.
- The floating button (`AssistantFloat.vue`, in `Shell.vue`) brings the same conversation to every page but its own. Each person turns it on in Settings → Tock (`preferences.assistantButton`, off at first, on this device) and can drag it or move it with the arrow keys (`assistantSpot`). The page and the panel both show `AssistantChat.vue`.
- Settings → Tock (`AssistantSettingsController`): on or off, provider, model, messages per person each day, and one API key for each provider. A key is tried (`ChatProvider::check`) before it is saved, stored encrypted and never returned. The models and addresses are the list in `config/smackchat.php` → `assistant`; nothing else can be chosen.
- `AssistantSetting::status()` is what everyone may know. It is in `GET /workspaces/{slug}` and in `GET /members`, which every tab polls, so turning it on or off reaches an open tab.
- `POST /assistant/messages` (`text`, `conversation`) answers with lines of JSON while the model writes: `start`, `text`, `step`, `action`, then `done` or `error`. A `ping` every two seconds of silence is how the server finds out that the person left. Errors before that are normal JSON answers. One answer at a time for each person (409), and the daily limit is a 429. `AnswerWriter` is the loop: ask, look up, ask again, with a limit on rounds, lookups, suggestions and time (`max_*` in the config). A provider's stream is read through `WatchedStream`, or neither Stop nor the time limit works while a model thinks.
- Nothing is queued: the request stays open while the model writes. When a server in front holds the answer back, it arrives in one piece and still works.
- `Toolbox` is the whole list of what a model can ask for. `get_`, `find_` and `list_` tools read (`Lookups`): they call the controller behind the same page as the person who asks, so its permission checks apply, and pass on named fields only. `suggest_` tools (`Suggestions`) make a card (`assistant_actions`) and change nothing.
- Most tools are for everyone. `needs` in `Toolbox` limits the rest: a permission (`attendance.view`, `leave.manage` for leave types and quotas), or `decides` for the owner and whoever approves someone's leave. Suggestions are for one's own work (clock, leave, status, messages, channels), for deciding on leave, and for leave types and quotas.
- A suggestion is confirmed once, within 30 minutes, by its own person: `POST …/actions/{action}/confirm`, then the client carries it out with the normal API (`resources/js/assistantActions.js`), then `…/result` says how it went, for the card and the next answer. The confirmation is in the audit log, by type only. A chat message is sealed in the browser like any other.
- A person's conversations are theirs alone, the owner included. They are encrypted at rest, in `/me/export`, and deleted with the account or 90 days after the last message, on every plan. `assistant_usage` counts messages and tokens apart from them, so deleting a chat gives nothing back.
- Each provider is one class behind `ChatProvider`. What a model thought is sent back only within one answer. Later questions carry the text of the conversation and what became of the suggestions, not what was looked up: the model looks again. Claude Opus asks for `fallbacks`, so Anthropic can let another Claude model answer when Opus declines.
- The model writes Markdown. `lib/markdown.js` turns it into objects and `AssistantText.vue` draws them: no `v-html`, no pictures, links to the web and email only.
- To try it without a real provider, point `SMACKCHAT_ASSISTANT_*_URL` at a server of your own.

## File map

| Area | File |
| --- | --- |
| Routes | `routes/api.php` |
| Messages | `MessageController`, `MessageHistory`, `MessageWriter`, `MessagePresenter` |
| Chat in the browser | `lib/conversation.js`, `lib/timeline.js`, `lib/scroll.js`, `conversations.js`, `outbox.js`, `MessageRow.vue`, `PendingMessage.vue` |
| Read receipts | `ReadReceipts`, `lib/receipts.js`, `MessageReaders.vue` |
| E2E | `app/Support/E2eSealer.php`, `resources/js/e2e.js`, `E2eController` |
| URL tokens | `app/Support/OpaqueId.php` |
| Files and storage | `FileStore`, `FileMover`, `BucketCheck`, `StorageBucket`, `StaleFile`, `StorageSettingsController`, `StorageSettings.vue` |
| Chat files | `AttachmentController`, `ChatFiles`, `UploadRules`, `resources/js/lib/uploads.js`, `attachments.js` |
| Channels | `ChannelController`, `ChannelAccess`, `ChannelPosting.vue` |
| Polls | `PollController`, `Polls`, `resources/js/polls.js`, `lib/ballot.js`, `PollCard.vue`, `PollComposer.vue`, `PollVoters.vue` |
| Huddles | `CallController`, `CallService`, `resources/js/stores/calls.js`, `CallDock.vue` |
| Realtime key | `RealtimeSettingsController`, `AblyPublisher` |
| People | `MemberController`, `InvitationController` |
| Employee records | `EmployeeController`, `EmployeeRecord`, `EmployeeDocument`, `EmployeeView.vue`, `resources/js/lib/employees.js` |
| Reading documents | `DocumentScan.vue`, `resources/js/lib/scan.js`, `scanPage.js`, `identity.js` |
| Permissions | `app/Support/Permissions.php`, `WorkspaceMember::allows`, `resources/js/lib/permissions.js`, `AccessView.vue`, `AccessSwitches.vue` |
| Attendance | `AttendanceController`, `AttendanceService`, `AttendanceLedger`, `AttendanceTally`, `LedgerFilter`, `AttendanceView.vue`, `AttendanceLedger.vue` |
| Attendance exports | `AttendanceWorkbook`, `MachineWorkbook`, `app/Support/XlsxFile.php`, `XlsxSheet.php` |
| Changing who is on a machine | `BiotimeCommands`, `BiotimeCommand`, `MachineAccessController`, `MachineAccess.vue`, `MachineOffices.vue`, `resources/js/lib/machine.js` |
| Attendance machines | `ConnectorController`, `OfficeController`, `MachineAttendance`, `ConnectorTokens`, `AuthenticateConnector`, `AttendanceSettings.vue` |
| Schedule | `ScheduleController`, `SpecialHours`, `SpecialHours.vue`, `resources/js/lib/schedule.js` |
| Leave | `LeaveController`, `LeaveSettingsController`, `LeaveService`, `LeaveBalances`, `LeaveCalendar`, `LeavePlanner`, `app/Support/LeaveLedger.php`, `LeaveView.vue`, `LeaveSettings.vue`, `resources/js/lib/leave.js` |
| Payroll | `app/Services/Payroll/*`, `PayrollCalculator`, `PayrollRules`, `PayPeriods`, `Money`, `PayrollView.vue`, `PayrollRunView.vue`, `resources/js/components/payroll/*`, `PayrollSettings.vue`, `resources/js/lib/payroll.js`, `resources/views/payslip.blade.php` |
| Assets | `AssetController`, `GatePassController`, `AssetSettingsController`, `AssetSettings.vue`, `app/Services/Assets/*`, `Paper`, `AssetsView.vue`, `AssetView.vue`, `GatePassView.vue`, `resources/js/components/assets/*`, `resources/js/assets.js`, `resources/js/lib/assets.js`, `resources/views/gate-pass.blade.php` |
| Approvals and the bell | `ApprovalController`, `NoticeController`, `Approvals`, `Notices`, `ApprovalsView.vue`, `ApprovalsHint.vue`, `BellPanel.vue`, `resources/js/stores/notices.js`, `resources/js/lib/approvals.js`, `notices.js` |
| Supplies | `SupplyRequestController`, `SupplySettingsController`, `app/Services/Supplies/*`, `AmountInWords`, `SuppliesView.vue`, `SupplyRequestView.vue`, `SupplySettings.vue`, `resources/js/components/supplies/*`, `resources/js/lib/supplies.js`, `resources/views/supply-request.blade.php` |
| HR management | `app/Services/Hr/*`, `HandlesHr`, `HrController`, `HrSettingsController`, `DepartureController`, `LetterController`, `LeavingEstimate`, `LetterWriter`, `RemindExpiries`, `HrView.vue`, `DepartureView.vue`, `resources/js/components/hr/*`, `HrSettings.vue`, `FeatureSettings.vue`, `resources/js/lib/hr.js`, `resources/views/hr-letter.blade.php` |
| Office presence | `OfficePresence`, `OfficeNetwork`, `resources/js/lib/place.js` |
| Billing | `BillingController`, `config/smackchat.php` |
| Push | `PushController`, `resources/js/push.js`, `PushPayloads` |
| Mobile | `MobileAuthController`, `Concerns/SignsPeopleIn`, `NativePushController`, `NativePushNotifier` |
| Live | `office.js`, `realtime.js`, `AblyPublisher` |
| Assistant | `AssistantController`, `AssistantSettingsController`, `app/Services/Assistant/*`, `AssistantView.vue`, `AssistantFloat.vue`, `AssistantChat.vue`, `TockMark.vue`, `AssistantSlip.vue`, `AssistantSettings.vue`, `resources/js/stores/assistant.js`, `assistantActions.js`, `lib/markdown.js` |
| On-device AI | `resources/js/ai.js`, `resources/js/agent.js`, `resources/js/workers/ai.worker.js` |
| Chat UI | `ChannelView.vue`, `Composer.vue`, `resources/css/app.css` |
| Tests | `tests/Feature/OfficeChatTest.php`, `ChannelPostingTest`, `PollsTest`, `ReadReceiptsTest`, `OfficePresenceTest`, `MachineAttendanceTest`, `SpecialHoursTest`, `BiotimeCommandsTest`, `LeaveTest`, `PayrollTest`, `PayrollAccessTest`, `AssetsTest`, `SuppliesTest`, `HrTest`, `ApprovalsTest`, `PermissionsTest`, `MemberAccessTest`, `EmployeeRecordsTest`, `AttachmentStorageTest`, `CompanyStorageTest`, `AssistantTest`, `AssistantProvidersTest`, `MobileAuthTest`, `NativePushTest`, `tests/Unit/*` |

## Run

```bash
docker compose up -d
php artisan migrate --seed
php artisan serve
npm run dev
php vendor/bin/pint --dirty
php artisan test --filter=Name
```

Serve is often `127.0.0.1:8001` when `:8000` is another app. Vite is port 5173. Seed: Northwind Studio. `ada@northwind.test` owner, `lin@northwind.test` admin, `grace@northwind.test` member. Password `password`. Timezone Asia/Dubai.

## Production ops

- `PRODUCTION.md` is the launch checklist. Read it before the first customer.
- Cron: `* * * * * php artisan schedule:run` runs history pruning, audit retention, `smackchat:sweep-calls` and `smackchat:close-polls` (every minute), `smackchat:build-attendance`, `smackchat:close-days` and `smackchat:check-connectors` (attendance machines), `smackchat:show-payslips` (hourly, on payday), `smackchat:remind-gate-passes` (hourly), `smackchat:remind-expiries` (hourly), `smackchat:move-files` (older files into each company's bucket), and `smackchat:backup` (dump + files of this server, to `backups/` in the server's own R2 bucket; only the newest is kept). Without `R2_*`, or while R2 is away, backups stay in `storage/app/backups`.
- No trusted proxy by default. Add real proxy IPs in `bootstrap/app.php`; never `'*'` (office presence and rate limits read the client IP).
- `SECURITY`: password reset at `/api/forgot-password` and `/api/reset-password`; account export/delete at `/api/me/export` and `DELETE /api/me`; audit at `GET /api/workspaces/{slug}/audit` (owner/admin).
- Tests: `SecurityTest` covers proxy spoofing, login lockout, reset, Ably capability, audit, export, deletion, backup, health.
