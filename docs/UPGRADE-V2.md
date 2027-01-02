# Upgrade to SmackChat V2

For whoever runs the server. The people who use SmackChat have their own guide inside the app: press your name at the foot of the sidebar, then **What is new in V2**. The guide for employees opens there too, as a PDF to print or download.

V2 is a new design of the same app. Messages, files, attendance, leave, payroll and encryption keys stay as they are. Each person sees a short welcome once.

## What changes on the server

| | |
| --- | --- |
| Database | One new column, `users.welcome_seen`. Nothing is changed or deleted. |
| `.env` | Nothing new. |
| PHP packages | The same as in the last V1. |
| JavaScript packages | New ones, so the frontend has to be built again. CI does that. |
| Cron, R2, Ably, push keys | The same. |
| Phone app | Keeps working. It uses the same API. |

## Before

1. Merge nothing that is not ready: everything on `staging` comes along.
2. Try it on `https://staging.wssmanagement.com`: sign in, send a message, check in, ask for leave, open a PDF.
3. Look at the newest backup, in the server's R2 bucket or in `storage/app/backups`. The deploy makes another one before it touches the database, but it goes on when that fails.
4. Choose a quiet hour. The site shows a maintenance page for a moment, and everyone moves to V2 at once.

## Upgrade

**With GitHub Actions** (wssmanagement.com)

1. Merge `staging` into `main` with **Create a merge commit**.
2. Watch the run under Actions: tests, the migration on MySQL, the build, then the deploy.
3. When the deploy stops at "Verify SSH key login" with a timeout, nothing was copied. Choose **Re-run failed jobs**.

**By hand** (another server)

```bash
git fetch origin
git checkout main
git pull
npm ci
npm run build
bash deploy.sh
```

`deploy.sh` puts up the maintenance page, makes a backup, installs the PHP packages, migrates, and opens the site again.

## After

- [ ] `/up` answers, and the sign-in page has the new design.
- [ ] The welcome opens once, and not again after a reload or on another device.
- [ ] A message arrives on a second device, and a file opens.
- [ ] Check in and check out work, and the day is in Timesheets.
- [ ] A phone that had SmackChat installed shows V2 after it was closed and opened again.

## Go back to V1

The last V1 is the branch `v1-main`. It works with the database of V2: it does not know the new column and leaves it alone. Do not roll back the migration, and do not restore a backup: that would lose what people wrote since.

- **With GitHub Actions:** start the CI/CD workflow by hand on `v1-main`. Its workflow deploys to production. That is also why nobody should start it there for any other reason.
- **By hand:** the same steps as above with `git checkout v1-main`.

Then revert the merge on `main` before anything else is pushed there, or the next deploy brings V2 back.

## Tell your people

> SmackChat has a new look from today. Your messages, hours and leave are all where they were, and your password is the same. When you open it, a short welcome shows you around. What moved is under your name, at the foot of the sidebar: "What is new in V2". Still the old look? Reload the page, or close the app and open it again.
