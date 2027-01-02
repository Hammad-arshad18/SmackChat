<div align="center">

<img src="public/brand/logo-mark-256.png" alt="SmackChat logo" width="112" height="112">

# SmackChat

**Office chat, attendance, leave and payroll in one workspace.**

Encrypted messaging, calls, a time clock and employee records for one company, on your own server.

[![CI/CD](https://github.com/Hammad-arshad18/SmackChat/actions/workflows/ci-cd.yml/badge.svg?branch=main)](https://github.com/Hammad-arshad18/SmackChat/actions/workflows/ci-cd.yml)
![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php&logoColor=white)
![Laravel 12](https://img.shields.io/badge/Laravel-12-FF2D20?logo=laravel&logoColor=white)
![Vue 3](https://img.shields.io/badge/Vue-3-4FC08D?logo=vuedotjs&logoColor=white)
![MySQL 8.4](https://img.shields.io/badge/MySQL-8.4-4479A1?logo=mysql&logoColor=white)

[Features](#features) · [Screenshots](#screenshots) · [Getting started](#getting-started) · [Configuration](#configuration) · [Security](#security-and-privacy) · [Development](#development) · [Deployment](#deployment)

<br>

<img src="docs/images/today.webp" alt="The Today page: a running shift timer, who is online, unread messages and hours this week" width="920">

</div>

## Overview

Each company gets a workspace with channels, direct messages and calls. The same workspace records who is at work, turns each checkout into a timesheet entry, and handles leave requests, employee records, payroll and company assets.

SmackChat is a Laravel API with a Vue single-page app that installs as a PWA. The API also has bearer-token sign-in and native push for a mobile app.

## Features

### Communication

- **Conversations:** public and private channels, direct messages, threads, reactions, forwarding, read receipts and drafts.
- **Announcement-style channels:** limit who can send in a private channel.
- **Polls:** one or several choices, anonymous if wanted, with a closing time, in public and private channels.
- **Calls:** one-to-one audio and video in direct messages.
- **Offline sending:** messages wait without a connection and go out in order when it returns.
- **Search:** <kbd>⌘</kbd> <kbd>K</kbd> finds people, conversations, actions and messages.
- **Notifications:** web push in the browser, and native push for iOS and Android.
- **Themes:** light, dark or the device's own, in seven colours or one that each person picks for themself.

### Attendance and leave

- **Time clock:** check in, take breaks and check out. Checkout posts the day's hours to Timesheets.
- **Office presence:** optionally require an approved network, a location, or both.
- **Attendance machines:** import punches from BioTime 8.5 through the separate SmackChat Connector for Windows.
- **Reports:** monthly overview, team summary and Excel export.
- **Leave:** yearly quotas, half days, carry-over, approvals and a view of who is away. Everyone follows their own requests from asked for to used.

### Payroll

- **Payslips from attendance:** salaries by the month, day or hour, with overtime, unpaid leave, absence and lateness by the company's own rules.
- **Pay items:** allowances, taxes in steps and contributions, set up by the company. No country's rules are built in.
- **Deductions with a reason:** each one says which days it is for. Taking less or removing one needs a reason and someone else's approval, and who asked, who approved and why stays in the history.
- **Past periods:** older months can be worked out too, for example to compare them with payrolls made by hand.
- **Approval:** one person prepares, another approves, and the approver sees what changed since last time.
- **Advances, loans and expenses:** asked for in the app, approved, and settled with the next payslip.
- **Final settlements, several currencies, Excel files and a payment list.** SmackChat does not send money.
- **Private by default:** only the owner sees payroll, admins included only when the owner gives it to them.

### Assets

- **What the company owns:** purchase details, photos and invoices, who uses each item now and who had it before.
- **Gate passes:** a numbered pass to print and sign whenever something leaves the office, for a repair, another office or someone's home.
- **Repairs:** follow-up notes, a reminder when something is late, what the repair cost, and back to the person who had it.
- **Separate access:** seeing, editing, handing out, gate passes and prices are given one by one. Off until the company turns it on.

### Approvals and notifications

- **One page for every decision:** leave, advances, expenses, payrolls, supplies and HR letters, with what is needed to decide.
- **Live notifications:** a request or an answer pops up at once, stays in the bell, and reaches the phone.

### Supplies

- **Office supplies requests:** a form with quantity, urgency and remarks, and the usual items one press away.
- **Digital approval:** the owner, or whoever the owner chooses, approves; their name, the time and a verification code sign the form.
- **Until it is there:** the money released, in numbers and words, the items issued, and received. Prints as one form at any step. Off until the company turns it on.

### Recruitment

- **Job openings and candidates:** staff add the people who applied, from LinkedIn or anywhere, one CV or a batch at a time. One profile for each person, with an application for each opening.
- **Shortlist, interview, offer:** move candidates through the stages, plan interviews with colleagues who then say what they thought, and email the candidate the time with a calendar file.
- **Offers by email:** the recruiter sends the offer with its terms as a table, the offer letter attached, and Accept and Decline buttons. The candidate answers on a page without needing an account, and the recruiter is told.
- **A hire becomes an employee:** hiring sends the invite; when they accept, the job title, department, first day and their CV are in their employee record.
- **Careful with people's data:** interviewers see only the candidates they talk to, nobody sees their own candidacy, and people who were not hired are deleted after the time the company chose. CVs are files the server can read, not end to end encrypted. When a recruiter asks Tock to read a CV, its text goes to the company's AI provider without the name and contacts.
- **AI for the wording:** Tock, or the AI on the device, writes a job description and its requirements from the job title, and improves the emails to candidates. Names, contacts and figures stay out of what leaves, and nothing is saved or sent until the recruiter says so. Off until the company turns it on.

### Feed

- **A company feed:** people post words, pictures and documents, and others react and comment. Pinned posts stay on top.
- **A real editor:** headings, bold, lists, quotes, code, links, emoji and @mentions, with AI that drafts a post or improves the wording, from the company's own assistant or on the device.
- **Made for looking:** pictures are shown together, documents are known by their colour, and everything opens inside the app.
- **Post it later:** a post can be scheduled for a day and a time. Until then only its author sees it, and can change it, post it at once or take it back.
- **The company decides:** everyone posts, or only chosen people for a feed of announcements. Comments and reactions can be turned off. Off until the company turns it on.

### HR management

- **HR dashboard:** headcount, who came and left, attendance, what needs attention, and for those who see payroll its cost.
- **Expiry reminders:** before a visa, ID, passport, contract or probation runs out, on days the company chooses.
- **Letters:** certificates and other letters filled in from employee details, asked for by people and issued with a number, a signature line and a verification code. The company's own AI, which never sees whom a letter is about, or the one on the device helps with the text. Choosing a letter fills in the text, the table of details and what the AI is asked, missing details are asked for in fields, and the page is seen as it will print. Three looks in the company's colour, with its address and contacts.
- **Offboarding:** last day, visa cancellation and a clearance checklist, and the files of former employees.
- **Gratuity estimate:** what end-of-service pay comes to on any date, by the company's own payroll rules.
- **Only what a company needs:** each part, and HR altogether, has its own switch under Settings, Features. All of it is off at first.

### People and administration

- **Roles and access:** owner, admin and member, plus single permissions the owner gives on one page, by person or by permission.
- **Closing access:** revoke someone's access and restore it later without removing them, or reset their password with a link that only they get.
- **Employee records:** work details and documents, with on-device reading of passports, IDs and visas. People add their own documents, several at once, and each waits until someone the owner chose approves it.
- **Company storage:** each company can connect its own Cloudflare R2 bucket. Every file is encrypted before it is stored there, each with a key of its own.
- **Audit log:** administrative changes, visible to the owner and admins.

### AI

- **Tock:** an optional assistant that uses the company's own Claude, ChatGPT or OpenCode key. It answers with what the person asking may see, including their own pay, items, supplies requests and HR letter requests where the company uses those, and changes nothing until they confirm.
- **On-device AI:** rewrites, drafts and summarizes in the browser, without sending the text to the server.

## Screenshots

| Chat and threads | Dark theme |
| :---: | :---: |
| <img src="docs/images/chat.webp" alt="A channel with a thread open beside it"> | <img src="docs/images/chat-dark.webp" alt="The same channel in the dark theme"> |
| **Attendance** | **Leave** |
| <img src="docs/images/attendance.webp" alt="A month of attendance, with who is working today"> | <img src="docs/images/leave.webp" alt="Leave balances, requests to decide and who is away"> |

<details>
<summary><b>More: themes, people and phone</b></summary>
<br>

<img src="docs/images/themes.webp" alt="The Today page in six of the colour themes, light and dark" width="760">

<img src="docs/images/people.webp" alt="The people directory with roles and presence" width="760">

<img src="docs/images/phone-today.webp" alt="Today on a phone" width="260"> <img src="docs/images/phone-chat.webp" alt="A channel on a phone" width="260">

</details>

The people and messages shown are made up.

## Tech stack

| Layer | Technology |
| --- | --- |
| Backend | PHP 8.2+, Laravel 12, Sanctum |
| Frontend | Vue 3, Pinia, Vue Router, PrimeVue, Tailwind CSS 4, Tiptap, Vite |
| Database | MySQL 8.4 (in-memory SQLite for tests) |
| Realtime | Ably, with HTTP polling as the fallback |
| Calls | WebRTC, peer to peer |
| Files | Cloudflare R2, or local disk until a bucket is connected |
| Delivery | GitHub Actions, SSH deploy to Hostinger |

## Getting started

### Requirements

- PHP 8.2 or later with the `curl`, `dom`, `fileinfo`, `gd`, `mbstring`, `openssl`, `pdo_mysql`, `pdo_sqlite`, `xml` and `zip` extensions
- Composer 2
- Node.js 20.19+ or 22.12+
- Docker, or your own MySQL 8 server

### Installation

```bash
git clone https://github.com/Hammad-arshad18/SmackChat.git
cd SmackChat

# Dependencies
composer install
npm ci

# Environment
cp .env.example .env
php artisan key:generate

# Database: wait until MySQL is healthy before migrating
docker compose up -d --wait
php artisan migrate --seed
```

Start the API and the frontend in two terminals:

```bash
php artisan serve
```

```bash
npm run dev
```

Open <http://localhost:8000>.

### Demo accounts

Seeding creates a company called **Northwind Studio**. Every account uses the password `password`.

| Person | Email | Role |
| --- | --- | --- |
| Ada Lovelace | `ada@northwind.test` | Owner |
| Lin Zhao | `lin@northwind.test` | Admin |
| Grace Hopper | `grace@northwind.test` | Member |

> [!WARNING]
> Seed only local and test databases. These credentials are public.

## Configuration

The defaults in [`.env.example`](.env.example) are enough for local development. Email is written to the log, including registration codes.

| Variable | Purpose | Without it |
| --- | --- | --- |
| `ABLY_KEY` | Live messages and events | The app polls |
| `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY` | Web push | No web push |
| `SMACKCHAT_CALL_TURN_*` or `SMACKCHAT_CALL_CLOUDFLARE_TURN_*` | Relay for calls across strict networks | Some remote calls cannot connect |
| `R2_*` | The server's own bucket, for backups | Backups stay on local disk |
| `SMACKCHAT_FILES_KEY` | The secret that files are encrypted with before they are stored | `APP_KEY` is used |
| `SMACKCHAT_SERVER_NAME` | Your company's name in the mobile app when someone connects | The app shows the address |
| `APNS_*`, `FCM_*` | Native push and call ringing for an app you build yourself | The app from the store is reached through Expo |
| `VITE_PRIMEVUE_LICENSE_KEY` | PrimeVue license, read at build time | PrimeVue shows a license notice |
| `SMACKCHAT_RETENTION_DAYS` | Message history on the standard plan | 90 days |

Owners connect a company's Ably key and R2 bucket in **Settings**. The owner or an admin adds the key for Tock there too. These are stored encrypted, not in `.env`.

> [!IMPORTANT]
> Back up `APP_KEY` separately. It decrypts the stored company keys and signs the attendance connector tokens. If it changes, those keys must be entered again and every connector needs a new token.

## Security and privacy

Messages people write are end-to-end encrypted: the browser encrypts them with AES-256-GCM, and the server stores only ciphertext. Each conversation has its own key, wrapped separately for every device.

Not everything is end-to-end encrypted:

| Data | Protection |
| --- | --- |
| Messages people write | End-to-end encrypted |
| Welcome posts and timesheet entries | Written by the server, encrypted at rest |
| Polls | The question and options are end-to-end encrypted. The server can read the votes |
| Attachments, photos, employee documents and every other file | Encrypted before they are stored (AES-256-GCM, a key for each file), so what is in the bucket cannot be read. The server has the keys. Not end-to-end |
| The feed: posts, comments, reactions and files | Words encrypted at rest, readable by the server. Not end-to-end |
| ID, passport and visa numbers, home address | Encrypted at rest |
| Call audio and video | Peer to peer over WebRTC. The server can read the signaling |
| Questions to Tock | Encrypted at rest, and sent to the AI provider the company chose |

Message search decrypts and filters on the device, so the search phrase is not sent to the server.

## Development

```bash
php artisan test                      # All PHP tests
php artisan test --filter=LeaveTest   # One test class
php vendor/bin/pint --dirty           # Format changed PHP files
npm run build                         # Production frontend build
```

Pull requests run the PHP tests, formatting check, dependency audits, frontend build, and a migration and seed on MySQL 8.4.

After changing a JavaScript dependency, regenerate the lockfile as described in [Release checks](PRODUCTION.md#release-checks), or the Linux build can fail.

### Project structure

```text
app/
  Console/Commands/      Scheduled and maintenance commands
  Http/Controllers/Api/  API endpoints
  Services/              Business logic
  Support/               Permissions, encryption formats and helpers
config/smackchat.php     Product settings
database/                Migrations and demo data
resources/js/            Vue app: views, components, stores and client encryption
routes/api.php           API routes
tests/                   Feature and unit tests
```

### Documentation

| Document | Contents |
| --- | --- |
| [AGENTS.md](AGENTS.md) | Product behavior, architecture and file map |
| [Rules.md](Rules.md) | Rules every change must follow |
| [PRODUCTION.md](PRODUCTION.md) | Launch checklist and service setup |
| [CONTRIBUTING.md](CONTRIBUTING.md) | How to make and submit a change |
| [SECURITY.md](SECURITY.md) | How to report a vulnerability |

## Deployment

> [!CAUTION]
> A push to `main` deploys to production once CI passes. Work on a branch and open a pull request.

Coming from V1? [Upgrade to V2](docs/UPGRADE-V2.md) has the steps, what to check and how to go back.

The [CI/CD workflow](.github/workflows/ci-cd.yml) builds the frontend, syncs the files over SSH and runs [`deploy.sh`](deploy.sh), which attempts a backup, runs the migrations and checks `/up`.

The server needs one cron entry:

```cron
* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
```

It runs backups, history pruning, attendance processing, call cleanup, closing polls and file moves. Work through [PRODUCTION.md](PRODUCTION.md) before the first customer.

### Plans

| Plan | Message history |
| --- | --- |
| Standard | 90 days |
| Archive | Kept forever |

The archive plan is listed at $7 per person each month. Billing is not connected to a payment provider: changing the plan charges nobody.
