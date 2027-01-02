# Production checklist

The code is ready for real users; the items below are infrastructure and
business decisions that cannot live in the repository. Work top to bottom.

## Before the first customer

1. **Environment** — `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` =
   the exact public URL, `MAIL_*` pointed at a real SMTP provider, and a
   `MAIL_FROM_ADDRESS` on your own domain. `LOG_STACK=daily` (default in
   `.env.example`).
2. **HTTPS** — terminate TLS at the proxy and keep `APP_URL` on `https://`.
   The app forces HTTPS URLs and secure session cookies in production.
3. **Reverse proxy** — the app trusts no proxy headers by default. If you put a
   load balancer or CDN in front of it, add its addresses in
   `bootstrap/app.php` (`trustProxies(at: [...])`). Never use `'*'`: it lets a
   client spoof the IP used by office presence and rate limits.
4. **Backups** — `php artisan smackchat:backup` runs daily from the scheduler
   and puts the dump, and an archive of the files still on this server, in `backups/` in the server's own R2 bucket (`R2_*` below).
   Without those keys, or while R2 does not answer, it stays in
   `storage/app/backups`: then copy that directory off the server. Back up `.env`
   separately: `APP_KEY` decrypts server-side posts and old URLs, and signs the
   office tokens. If it changes, every office needs a new connector token.
   It also decrypts the R2 keys of every company: without it no file in their
   buckets opens until each owner enters the keys again.
   Files are encrypted with it as well, unless `SMACKCHAT_FILES_KEY` is set: then
   keep that one just as safe, away from this server. A file whose key is lost
   cannot be opened by anyone, from a backup either. To change either, put the old
   one in `APP_PREVIOUS_KEYS` or `SMACKCHAT_FILES_PREVIOUS_KEYS` and leave it there.
   Payroll depends on it most: every salary, payslip and bank account is encrypted
   with it, and nobody can enter those again. Without `APP_KEY` they are lost. To
   change it, put the old key in `APP_PREVIOUS_KEYS` and leave it there.
   The backup does not contain files kept in a company's bucket, only their names.
   Only the newest is kept: each night's, and the one before each deploy, replaces
   the last. To go back to a day before that, copy it somewhere else in time, or
   give `--keep=` in `routes/console.php` and `deploy.sh`.
5. **Scheduler** — add one cron entry:
   `* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1`.
   Without it, history pruning, audit retention, and backups never run, and
   attendance machine days are never settled or posted to Timesheets. Payslips that
   a company shows on payday would not appear either.
6. **Queue** — nothing is queued today; push and email run after the response
   using `defer()`. If you later move work to jobs, run `queue:work` under
   supervisor and add `php artisan queue:restart` to `deploy.sh`.
7. **Health** — point the uptime monitor at `/up`. It fails when MySQL is
   unreachable.

## Where it runs

- The site is `https://wssmanagement.com` on Hostinger. The app is in
  `~/domains/wssmanagement.com/smackchat`, and that site's `public_html` is a link to
  its `public` folder. CI deploys there (`SSH_DEPLOY_PATH`).
- `chat.lbycargo.com` was the address before. Its pages forward to the new one, and
  `/api` is still answered there by the same app: office connectors keep the address
  that is in their token and do not follow redirects, and mobile apps built before the
  move have it built in. Keep that subdomain until every office has a new token and
  everyone has a newer app.
- After changing the address: put it in `APP_URL` and `SANCTUM_STATEFUL_DOMAINS`, in the
  CORS policy of every R2 bucket, then open **Settings → Storage** there and check the
  browser again.

## Staging

- `https://staging.wssmanagement.com` is a site of its own on the same hosting account:
  `~/domains/staging.wssmanagement.com/smackchat`, with its own database and `.env`. A push or
  merge to the `staging` branch deploys it once CI is green. `.github/workflows/ci-cd.yml` says where to
  change that.
  Only `main` deploys production; a workflow that is started by hand on any other branch goes to staging.
- To try a change: merge its branch into `staging`, test there, then merge the same branch into
  `main`. Do not merge `staging` into `main`: it may hold changes that are not ready.
- Its `.env` says `APP_ENV=staging`. That puts the SANDBOX label at the top of every page, so nobody takes
  it for production. Never set that on production.
- Its `.env` has no R2, FCM, APNs, TURN or Ably keys, and `MAIL_MAILER=log`: email is written to
  `storage/logs`, not sent. Never put any of those production keys there. Its `APP_KEY` is its own.
- To copy production's data again, on the server:
  `cd ~/domains/staging.wssmanagement.com/smackchat && bash scripts/refresh-staging.sh`.
  It replaces everything in the staging database. Sign-ins, push tokens, bucket keys, Ably and AI
  keys and invites are left out, and files are not copied. The rest is real personal data:
  protect staging like production.
- Copied data opens there only because production's `APP_KEY` is in `APP_PREVIOUS_KEYS` in staging's
  `.env`. Without it a copied workspace does not open at all ("SmackChat is not answering"): automatic
  posts are encrypted with that key, and so are salaries and ID numbers. If production's key ever
  changes, add the new one there too, then run `php artisan config:cache`.

## Accounts and services to connect

- **Error tracking** — add Sentry, Flare, or Bugsnag. Nothing reports to a
  dashboard today.
- **Payments** — the Plans page only flips a flag; no money moves. Wire Stripe
  (or your provider) with a webhook, invoices, seat reconciliation, and a
  grace period before enabling the “Forever archive” price.
- **Email deliverability** — SPF, DKIM, and DMARC for the sending domain, or
  verification and reset mail will land in spam.
- **Huddles** — audio/video is peer to peer WebRTC and needs HTTPS. Set
  `SMACKCHAT_CALL_ICE_SERVERS` to a comma-separated list; a STUN server is
  enough inside one office network, but remote people need a TURN server
  (for example coturn) or calls fail behind strict NAT/firewalls. Set
  `SMACKCHAT_CALL_TURN_URL` to one or more comma-separated TURN URLs, plus
  `SMACKCHAT_CALL_TURN_USERNAME` and `SMACKCHAT_CALL_TURN_CREDENTIAL` when your
  TURN server needs credentials (hosted TURN or coturn).
  Shared hosting cannot run coturn: use Cloudflare Realtime TURN instead
  (dashboard → Realtime → TURN, create a key; $0.05 per GB relayed) and set
  `SMACKCHAT_CALL_CLOUDFLARE_TURN_KEY_ID` and
  `SMACKCHAT_CALL_CLOUDFLARE_TURN_TOKEN`. The server fetches day-long
  credentials, caches them, and sends them with the workspace and with each
  call start and join. Without any TURN server, calls between phones on
  mobile data often fail to connect.
  Calls are for direct messages. `SMACKCHAT_CHANNEL_CALLS=true` brings them back
  to channels, with groups on the archive plan.
  There is no media server: every participant sends one stream to every other
  participant, so keep `SMACKCHAT_CALL_GROUP_LIMIT` at 8 or lower. The free
  plan is one-to-one; groups belong to the archive plan. Tapping a call push
  opens the app and joins the call; a closed web app cannot ring like a
  native phone.
- **Ably** — `ABLY_KEY` is the fallback for every workspace. An owner may paste
  the office's own Ably key in **Settings → Realtime**; it is encrypted with
  `APP_KEY` and never returned by the API. Keep `APP_KEY` backed up or that key
  becomes unreadable.

- **AI assistant (Tock)** — off until an owner or admin turns it on in
  **Settings → Tock** with the company's own API key for Claude
  (Anthropic), ChatGPT (OpenAI) or OpenCode. The provider bills the company; the
  daily limit per person keeps that in hand. Set a spending limit at the provider
  too. The key is encrypted with `APP_KEY`: when that changes, the assistant is off
  until the key is entered again. Nothing is needed in `.env`.
  An answer keeps one PHP process busy while it is written, two and a half minutes
  at most, so `max_execution_time` and the web server's timeout should allow 180
  seconds. Text should appear bit by bit; if it arrives in one piece, something in
  front of PHP (compression or a proxy cache) is holding it back.
  Claude Opus 5.6 needs a provider account that keeps requests for 30 days.
- **Files (Cloudflare R2)** — every company connects its own private bucket in
  **Settings → Storage** (owner only): the account ID or S3 API address, the
  bucket, and an R2 API token with "Object Read & Write" for that bucket only.
  The keys are tried before they are saved and stored encrypted with `APP_KEY`.
  The page shows the CORS policy the bucket needs for direct uploads; without it
  files go through this server and still end up in the bucket. No public URL or
  custom domain on the bucket.
  A company without a bucket keeps its files in `storage/app/private`. Once it
  connects one, the scheduler moves them (`php artisan smackchat:move-files`,
  `--dry-run` to look first) and keeps the originals. Delete those with
  `php artisan smackchat:delete-old-copies` when you are satisfied.
- **Encrypted files** — every file is encrypted before it is stored, in a bucket
  and on this server (`SMACKCHAT_ENCRYPT_FILES`, on by default). Nothing has to be
  set: the key of each file is drawn from `SMACKCHAT_FILES_KEY`, or from `APP_KEY`
  while that is empty. Files that were stored before are encrypted by the same
  `smackchat:move-files`, a part each minute, and they keep opening meanwhile.
  To do it all at once after the update, on this server's disk and in every bucket:
  `php artisan smackchat:encrypt-files --dry-run` says what is not encrypted, and
  `php artisan smackchat:encrypt-files` encrypts it and says what is left. It can
  be stopped and run again. **The originals stay, not encrypted, until you run
  `php artisan smackchat:encrypt-files --delete-originals`** (or
  `smackchat:delete-old-copies`): open a few files first, then run it for the
  disk and the buckets to hold nothing readable. The mobile app loads and sends
  encrypted files through this server until it can encrypt itself.
- **Payroll** — off until the owner turns it on in **Settings → Payroll**. Nothing is
  needed in `.env`. No country's rules are built in: each company enters its own taxes
  and rates, and should have them checked by an accountant. SmackChat does not send money.
- **Assets** — off until the owner or an admin turns it on in **Settings → Assets**. Nothing is
  needed in `.env`. Late gate passes are reminded of by the scheduler.
- **HR management** — off until the owner or an admin turns it on in **Settings → Features**, part by
  part. Nothing is needed in `.env`. Expiry reminders go out by the scheduler. Read the letter templates
  before using them, and have the steps for end-of-service pay in Payroll checked against your law.
- **Supplies** — off until the owner or an admin turns it on in **Settings → Supplies**. Nothing is
  needed in `.env`. The owner chooses who approves; set the prefix and next number before the first request.
- **Recruitment** — off until the owner or an admin turns it on in **Settings → Features**. Nothing is
  needed in `.env`. CVs go to the company's bucket. Candidates are emailed through this server's
  mailer with the recruiter as `Reply-To`, so check that mail is delivered before relying on it.
  The Accept and Decline buttons of an offer email lead to `APP_URL/offer/…`, so `APP_URL` has to be
  the address people reach from outside.
  The scheduler deletes people who were not hired after the time set in **Settings → Recruitment**
  (`php artisan smackchat:prune-candidates`, each night; a year at first).
- **Feed** — off until the owner or an admin turns it on in **Settings → Features**. Nothing is
  needed in `.env`. Its pictures and documents go to the company's bucket like chat files; without
  one that browsers can reach, each picture is a request to this server, so connect a bucket and let
  its CORS check pass before a large company uses it. `upload_max_filesize` and `post_max_size`
  must allow 20 MB.
- **Smaller pictures** — pictures sent in chat or posted on the feed are compressed on
  this server before they are kept: a JPEG is written again at quality 85
  (`SMACKCHAT_JPEG_QUALITY`), a PNG is packed again without changing a point. It
  needs PHP's `gd` extension with JPEG and PNG; without it pictures are kept as they
  came. Opening a phone's photo takes about 80 MB for a moment, and a request may
  raise PHP's `memory_limit` to 512 MB for that; where the host forbids it, large
  pictures are kept as they came. `SMACKCHAT_COMPRESS_PICTURES=false` turns it off.
  Pictures that were kept before this was added stay as they are.
- **The server's own bucket** — `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY`,
  `R2_BUCKET`, `R2_REGION=auto` and `R2_ENDPOINT` in `.env`, then
  `php artisan config:cache`. It takes the backups. Chat files and photos from
  before companies had their own bucket are still in it, so do not remove the keys
  or its CORS policy (`PUT`, `GET`, header `content-type`, the origin of `APP_URL`)
  while a company has not moved.
- **Mobile app push** — the native app signs in at `/api/mobile/*` for a
  bearer token and registers its push tokens at `PUT /api/push/native`.
  iPhones get message alerts through Expo, which needs no server keys; set
  `EXPO_ACCESS_TOKEN` only if the Expo project has enhanced push security on.
  Android phones get messages **and** call rings over FCM straight from this
  server when the app was built with the same Firebase project
  (`google-services.json`) as the FCM keys below.
  **With the app from the store and your own server, set no FCM keys.** Firebase
  only lets the app's own project send to it, so those phones register with Expo,
  which needs no key here. The server must be able to reach `exp.host`. With the
  app closed, such a ring may not have the Answer and Decline buttons; a tap opens
  the call.
- **Connecting the app** — people scan the QR code on the sign-in page or in
  **Settings → Workspace**, or type the address. It must be HTTPS with a valid
  certificate. Set `SMACKCHAT_SERVER_NAME` to your company's name; anyone who knows
  the address can read it. `GET /api/mobile/server` shows what the app sees. Update
  the server before people get an app that asks for the address: an older server has
  no answer to that, and the app cannot connect to it.
- **The app in invitation emails** — every invite has a Google Play link and QR code.
  Set `SMACKCHAT_PLAY_STORE=false` until the listing is public, or people get a
  "not found" page.
- **Call push for an app you build yourself** — a call rings a closed app the way a
  phone does only through the platform's own call push:
  - iOS (PushKit VoIP → CallKit): an APNs auth key (.p8) from the Apple
    developer account. Set `APNS_KEY_ID`, `APNS_TEAM_ID`, `APNS_KEY_PATH`
    (path to the .p8 on the server, outside `public/`), `APNS_BUNDLE_ID`
    (the app's bundle id; `.voip` is added), and `APNS_PRODUCTION=true` for
    App Store/TestFlight builds (`false` for development builds).
  - Android (ringing "Calls" notification with Answer / Decline): a Firebase project and a service
    account key JSON with the Firebase Cloud Messaging role. Set
    `FCM_PROJECT_ID` and `FCM_CREDENTIALS_PATH` (path to the JSON, outside
    `public/`).
  `FCM_CREDENTIALS_PATH` may be relative to the app root (for example
  `storage/app/firebase-service-account.json`; `storage/app` is gitignored and
  deploys never delete it). Run `php artisan config:cache` after editing
  `.env`. To check a live server, open the app's **Settings → Send a test
  notification**: it says whether FCM is set up, why not, and whether Firebase
  accepted this phone.
  Without them the app still gets an ordinary Expo notification for a call,
  but nothing rings. The server needs outbound HTTPS (and HTTP/2 for APNs, so
  PHP's curl must be built with HTTP/2) to `exp.host`, `api.push.apple.com`,
  `oauth2.googleapis.com` and `fcm.googleapis.com`. Run the migrations; they
  add `device_push_tokens`.

## Compliance

- Publish a privacy policy and a DPA. Messages are end-to-end encrypted, but
  attachments, profiles, attendance GPS/IP, and push endpoints and device push
  tokens are personal
  data stored on the server.
- Decide attendance retention (`SMACKCHAT_ATTENDANCE_RETENTION_DAYS`, `0` keeps
  forever; any other number also deletes imported machine history) and audit retention (`SMACKCHAT_AUDIT_RETENTION_DAYS`).
- Payroll is kept for good, finished payslips also after someone deletes their account,
  because most countries ask companies to keep them for years. Say so in your DPA.
- The history of an asset keeps the names of the people who had it, also after someone
  deletes their account. Say so in your DPA.
- Supplies requests keep the names of who asked, approved, paid, issued and received, also after one of
  them deletes their account. Say so in your DPA.
- Recruitment keeps data about people who are not users: candidates' names, contacts, CVs, what
  interviewers thought of them and what was offered. They are told of none of it by SmackChat, so
  your own privacy notice for applicants has to say so, with how long you keep it. When the assistant
  is on and a recruiter asks it to read a CV, the text of that CV goes to the company's AI provider
  without the name, emails, phone numbers, links and location; a street address inside the text can
  remain. When a recruiter asks it to help with the words of an opening or an email, that text goes
  there without names, addresses, links and figures. Say so in your DPA and in the notice for applicants.
- Posts and comments on the feed are encrypted at rest and readable by the server, unlike chat
  messages. Posts stay until someone deletes them. When the
  assistant is on, a post that someone asks it to help write goes to the company's AI provider, without
  the names of colleagues. Say so in your DPA.
- When the assistant is on, a person who asks it about their own pay, the items they have, their
  supplies requests, their letter requests or their notifications sends those, payslip amounts
  included, to the company's AI provider. Nobody else's are sent. Say so in your DPA.
- Account deletion and personal-data export are in **Settings → Account**.
  A sole owner's workspace is deleted with the account; shared workspaces must
  be handed over first.

## Release checks

- `php artisan test` (SQLite) and the `Migrate on MySQL 8` CI job must be green.
- `php vendor/bin/pint --test`, `composer audit`, `npm audit --omit=dev`.
- After changing JS dependencies, regenerate the lock so CI gets the Linux
  native binaries (Rollup, esbuild, Tailwind oxide, lightningcss):
  `rm package-lock.json && npm install --package-lock-only --os=linux --cpu=x64 --libc=glibc`
  then `npm ci && npm run build`. A lock generated with a plain `npm install`
  on macOS drops those packages and breaks the Linux build.
- Smoke-test the composer after a Tiptap upgrade: send a message with bold,
  italic, underline, a list, a link, an @mention, and an emoji.
- Attachments are opaque-linked (`/api/attachments/v1.…`); numeric ids return
  404 by design.
