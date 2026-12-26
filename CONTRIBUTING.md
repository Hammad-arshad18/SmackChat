# Contributing

Set the project up with [Getting started](README.md#getting-started), then read [Rules.md](Rules.md). Every change has to follow it. [AGENTS.md](AGENTS.md) describes how the product behaves and which file does what.

## Making a change

1. Create a branch from `main`, for example `feature/leave-calendar` or `fix/thread-scroll`. Never push to `main`: it deploys to production.
2. Keep to one topic, and match the code around it.
3. Add or update a test for the behavior you changed.
4. Open a pull request and fill in the template.

## Checks

```bash
php vendor/bin/pint --dirty
php artisan test --filter=NameOfTheTest
npm run build   # when JS, Vue or CSS changed
```

- **UI changes:** click through them in the browser, at a desktop width and under 1080px.
- **Migrations:** tests use SQLite and production uses MySQL 8, so they must work on both.
- **JavaScript dependencies:** regenerate the lockfile as described in [Release checks](PRODUCTION.md#release-checks).

CI runs the same checks, plus dependency audits and a migration on MySQL 8.4. A pull request needs all of them to pass.

## Commits

Write a short sentence that says what the change does, such as `Remove anyone from the attendance machine in Settings`.

## Security problems

Do not open a public issue. Follow [SECURITY.md](SECURITY.md).
