# Plan: BioTime attendance in SmackChat

Status: stages 1 to 4 and 6 are built, on the branch `feature/biotime-attendance` and in the `SmackChat-Connector` folder next to this one. Still to do: the connector on Windows and against the real BioTime, the mobile app (stage 5), and the trial (stage 7). `AGENTS.md` describes how it behaves now.

## 1. Goal

- Punches from the office attendance machines appear in SmackChat within seconds.
- Several offices, each with its own connector token, so punches cannot land in the wrong office.
- The owner chooses the attendance type for each office: SmackChat, machine, or both.
- All attendance history that BioTime still holds is imported.
- Every original punch is kept, so deductions and leave can be built on it later.

Not in this plan: deductions, leave, payroll, different working hours per office, and sending anything back to BioTime. SmackChat only reads from it.

## 2. How the parts fit

```
Machine ──> BioTime server ──> SmackChat Connector ──HTTPS──> SmackChat ──> web and mobile
            (office network)    (same Windows PC)              (Hostinger)
```

SmackChat is on Hostinger and cannot reach the office network, so the connector always makes the call outward. No router port is opened.

What we know about the current server:

| | |
|---|---|
| BioTime | 8.5, on a Windows computer in the office |
| Punches | `GET /iclock/api/transactions/` |
| Employees | `GET /personnel/api/employees/` |
| Machines | `GET /iclock/api/terminals/` |
| Webhook | None found, so the connector checks every 5 seconds |

## 3. The office token (JWT, never expires)

Each office gets one token. The owner creates it in Settings, sees it once, and pastes it into the connector.

```json
{
  "iss": "https://your-smackchat-address",
  "aud": "smackchat-connector",
  "sub": "connector:17",
  "workspace": 1,
  "office": 3,
  "jti": "random unique id",
  "iat": 1798200000
}
```

- `iss` is SmackChat's address, so pasting the token is enough for the connector to know where to send.
- There is **no `exp`**, so it never expires.
- **It can still be cancelled.** Every request looks up `jti` in the database. A cancelled token stops working on its next request. Without this, a leaked token would work forever.
- **It is not a login.** It works only on `/api/connector/*`. It cannot read messages, people, or attendance.
- **The token decides the office.** The office comes from the token, never from the request body.
- **It locks to the first PC that uses it.** Moving to another PC needs the owner to press "Allow a new computer".
- The token itself is not stored in SmackChat, only its `jti` and last four characters.
- Signing is HS256, with the algorithm fixed on the server. The signing key is derived from `APP_KEY`, so there is no new setting on Hostinger. If `APP_KEY` is ever changed, every office needs a new token.
- `web-token/jwt-library` is already installed through the Web Push package. It becomes a direct dependency instead of writing our own JWT code.

## 4. SmackChat Connector (Windows app)

### What it is

One installer with two parts:

- **Background service.** Starts with Windows, needs nobody signed in, and restarts itself after a crash.
- **Setup window.** Used to connect, choose machines, import history, and see status. Closing it does not stop the sync.

Built with .NET 10 and Avalonia, in its own repository. This needs a supported Windows version (Windows 10, Server 2016, or newer), so the BioTime PC's version must be checked first.

### Setup screens

1. **BioTime:** address, username, password, and a Test button.
2. **Office:** paste the token. It answers "Connected to: Floor 1" for you to confirm. More than one token can be added when one BioTime serves several offices.
3. **Machines:** tick the machines that belong to each office.
4. **History:** shows the oldest punch and the totals, then Start.
5. **Status:** last punch, last sync, waiting count, errors, pause, and an export of the log.

### How it syncs

| Job | How often | What it reads |
|---|---|---|
| Live | 5 seconds | Punches since the last one seen, with a 10 minute overlap |
| Recheck | 5 minutes | The last 48 hours, for machines that were offline |
| Deep recheck | Nightly | The last 35 days |
| Employees and machines | Hourly | Full list |
| Heartbeat | 1 minute | Tells SmackChat it is alive, with its version and any error |

The recheck jobs matter because a machine that was offline uploads old punches late. Reading only "newer than the last one" would miss them. SmackChat ignores anything it already has, so re-reading is safe.

The connector calls SmackChat only when there is something to send, plus the heartbeat. After a failure it waits longer between tries, up to 5 minutes. BioTime is the store, so nothing is lost while the internet is down.

### Security on the PC

- The token and BioTime password are encrypted with Windows data protection and never written to the log.
- Only a Windows administrator can open the setup window.
- It sends employee code, name, department, punch time, punch type, and machine. It never sends fingerprints, faces, or photos.
- It accepts only an `https://` SmackChat address.

## 5. Changes in SmackChat

### Database (new migrations, tested on MySQL 8 and SQLite)

| Table | Purpose |
|---|---|
| `offices` | Name, attendance type (`app`, `machine`, `both`), daily cutoff time |
| `biotime_servers` | One per BioTime installation, with its timezone. Employee codes and punch ids are only unique inside one server |
| `attendance_connectors` | One per token: office, `jti`, last four characters, PC, version, last seen, cancelled at |
| `attendance_terminals` | Machine serial number and its office. A serial is unique in the workspace |
| `attendance_identities` | BioTime employee, and the SmackChat person it is matched to (or none) |
| `attendance_punches` | Every original punch, never edited. Unique on BioTime server and punch id |
| `attendance_imports` | Progress of a history import |

Changed tables:

- `workspace_members`: `office_id`, the person's home office. It decides their attendance type.
- `attendance_days`: `source`, `office_id`, `timesheet_posted_at`, `missing_checkout`, `needs_review`.

Every existing workspace gets one office, "Main office", set to `app`, with all its people in it. **Nothing changes for anyone until the owner changes the type.**

### Connector API

A new `connector` middleware checks the token. These routes sit outside `auth:sanctum` and have their own rate limit.

| Route | Purpose |
|---|---|
| `POST /api/connector/hello` | Confirms the office and locks the token to the PC |
| `PUT /api/connector/terminals` | Sends the chosen machines |
| `PUT /api/connector/employees` | Sends the employee list |
| `POST /api/connector/punches` | Up to 500 punches. Answers saved, duplicate, or rejected for each |
| `PUT /api/connector/import` | History progress |
| `POST /api/connector/heartbeat` | Alive, version, last error |

A punch is rejected when its machine belongs to another office, or was never registered.

### Owner and admin API

Under `/api/workspaces/{workspace}`: manage offices, create and cancel tokens, match employees, assign people to offices, see sync status, review history conflicts, and correct a day.

Offices, attendance types and tokens are owner only. Matching, review and corrections are open to owner and admin. Every change is written to the audit log.

### How punches become a day

A new `MachineAttendance` service rebuilds a person's day from their saved punches each time one arrives. It does not use `AttendanceService::punch`, which refuses anything over 12 hours old and allows one check-out a day.

- Two punches within one minute count as one.
- **While the day is running**, punches alternate in and out, so someone at lunch shows as out, not still working. The day uses the existing `completed` status while they are out and goes back to `open` when they return. Mobile apps already installed understand both. The web card says "Out since 1:05 PM" instead of "Filed" until the cutoff.
- **At the cutoff** (04:00 by default), the first punch is check-in and the last is check-out. Breaks count only when the machine recorded them as breaks. The day is posted to Timesheets once.
- **Only one punch all day** is marked "missing check-out" with zero hours, for an admin to correct. The hours are never guessed.
- A punch between midnight and the cutoff belongs to the day before.
- A late punch for a finished day recalculates it, without posting a second time.
- An admin's correction is kept separately and is not overwritten by later punches.
- In `both`, app and machine punches are combined: the earliest check-in and the latest check-out win, and app breaks are kept. Today the app refuses a second check-in after a check-out, so that rule is relaxed for `both` until the cutoff.
- Someone who punches at two offices still has one day.

`AttendanceService::totalsFor` needs a small fix so a day with a missing check-out does not keep counting to now.

There is no way to correct a day in SmackChat today, so a small correction screen is part of this work.

### Attendance type rules

| Type | App buttons | Machine punches |
|---|---|---|
| `app` | Work as now | Saved, but do not change the day (except in a history import, section 6) |
| `machine` | Refused by the server and hidden in the app | Make the day |
| `both` | Work as now | Combined with the app's |

The server enforces this, so Ask AI, the command palette, and older mobile apps follow it too. A machine punch does not go through `OfficePresence`, because the machine is in the office. `Rules.md` and `AGENTS.md` need updating to say so.

### Live updates

- The person's own screens already listen for shift changes, and that is reused.
- The managers' "on the floor" list is **not** live today. A manager's browser only listens to their own shift. The fix is a small "attendance changed" event that makes managers' screens reload the list. It carries no names or times, because every member can hear that channel.
- Without Ably, screens keep refreshing on their timer as they do now.

### Screens

- **Settings → Attendance** (new section, owner and admin): offices and type, connector status, machines, employee matching, history import.
- **Create token** dialog: shows the token once, with Copy.
- **Attendance page:** office filter, machine badge, "missing check-out" and "needs review" marks, and correct a day.
- **Shift card, command palette, Ask AI:** hide punching for people on machine-only offices, and say "Punch at the office machine".
- **Excel export:** office and source columns.
- **Mobile app:** the same message in place of the buttons, and it stops queuing offline punches for those people.

### Scheduled jobs

These need the existing Hostinger cron (`schedule:run` every minute).

| Command | Runs | Job |
|---|---|---|
| `smackchat:close-days` | 5 minutes | Finish days after the cutoff and post timesheets |
| `smackchat:build-history` | 1 minute | Turn imported punches into days, in small groups |
| `smackchat:check-connectors` | 5 minutes | Mail the owner once about a block that failed or waited an hour. A quiet connector is only shown in Settings |

## 6. All-time history

1. The connector finds the oldest punch and shows the count of punches, employees, and years. Nothing is sent yet.
2. You match employees. Exact names are suggested, and you confirm each one.
3. You press Start. It sends month by month, oldest first, 500 punches at a time, and live punches always go first.
4. It can be paused, and it continues from the same place after a restart.
5. At the end it shows BioTime's count beside SmackChat's for each month, so a gap is visible.

Rules for old data:

- The import builds days up to a "history ends" date that you choose, whatever the office's attendance type. Normally that is the day before the office switches to the machine.
- No timesheet posts and no notifications.
- Days that already have SmackChat attendance are not overwritten. They go to a review list.
- Former employees stay unmatched, with their punches kept. Matching one later builds their days.
- Only what BioTime still holds can be imported.

**Old overtime needs care.** SmackChat knows only today's working hours and holidays. Before the import, past holidays should be added. If working hours changed over the years, tell us the dates, because old overtime would otherwise be calculated with the current hours.

`SMACKCHAT_ATTENDANCE_RETENTION_DAYS` must stay `0` on the live server. Any other number deletes old attendance, including what was just imported.

## 7. Build order

Each stage is its own branch and pull request. Merging to `main` deploys to the live site, so each stage must be safe on its own.

| Stage | Work | Done when |
|---|---|---|
| 0. Facts | Run `biotime_check.py`, check the PC and the machine | The open questions in section 9 are answered |
| 1. Offices | Tables, attendance type, Settings → Attendance, assigning people | Existing punching works exactly as before |
| 2. Token and receiving | JWT, connector API, saving punches, employee matching | A test script can send punches, and wrong-office ones are refused |
| 3. Days | Calculation, cutoff, corrections, live updates, web screens | A sent punch appears on screen, and test days match hand-worked answers |
| 4. Connector | Windows service, setup window, installer | Floor 1 punches reach SmackChat within about 10 seconds of reaching BioTime |
| 5. Mobile | Hide the buttons, stop offline punches, new app release | Checked on iPhone and Android |
| 6. History | All-time import, review list, monthly comparison | Monthly counts match BioTime |
| 7. Trial | One week on Floor 1 beside the current method, then Floor 2 | Differences are explained and the owner approves |

Stages 4 and 5 can run at the same time. During the trial the office stays on `app`, so machine punches are saved and can be compared without changing anyone's day.

## 8. Testing

- **Token:** cancelled, altered, wrong algorithm, wrong audience, second PC, and use on normal API routes are all refused.
- **Wrong office:** a machine from Floor 2 sent with the Floor 1 token is refused.
- **Duplicates:** the same 500 punches sent twice create 500 rows.
- **Days:** lunch, one punch, double tap, past midnight, late upload, two offices, holiday, off day, and `both`.
- **Existing behavior:** current attendance, office presence, and offline punch tests still pass.
- **Connector:** runs against a fake BioTime server for internet loss, BioTime restart, wrong password, and PC restart. Then on the real PC.

## 9. Open questions

| Question | Why it matters | Assumed until answered |
|---|---|---|
| What fields and filters does the real API return? | Decides how punches are read and matched | Punch id, employee code, time, type, and machine serial exist |
| Does the API need a BioTime superuser? | Its login route is named "Superuser" | A dedicated user, with the fewest rights that work |
| Which Windows version is on the BioTime PC, and is it always on? | Decides the installer and reliability | Windows 10 or newer, always on |
| Does Floor 2 have its own BioTime? | One connector or two | Its machine joins the current BioTime |
| Does anyone work past midnight? | Sets the cutoff | No, so 04:00 |
| How fast does the machine send punches to BioTime? | The connector cannot be faster than this | Within seconds |
| Did working hours change in past years? | Old overtime | No |

## 10. Risks

- **A never-expiring token leaks.** Limited by cancelling, the PC lock, the office limit, and connector-only access. Someone holding it could still try to send false punches for that office until it is cancelled.
- **The installer is not signed.** Windows will show a warning until we buy a code-signing certificate.
- **Wrong employee matching gives one person another's hours.** Matches are suggested but always confirmed by a person.
- **BioTime is reached over plain HTTP.** Running the connector on the BioTime PC keeps the password off the network.
- **Personal data grows.** The privacy page, account export, and account deletion must cover machine punches before the live import.
