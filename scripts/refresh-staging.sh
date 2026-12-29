#!/usr/bin/env bash
# Replaces the staging database with a copy of production. Run it on the server, by hand:
#
#   cd ~/domains/staging.wssmanagement.com/smackchat && bash scripts/refresh-staging.sh
#
# Production is only read. The copy goes straight from one database to the other, never through a file.
# What would let staging reach real people or real files stays behind: sign-ins, push tokens, the keys of
# the companies' buckets, Ably and AI keys, invites. Files are not copied, so old ones do not open there.
# Everything else is real data. Treat staging as you treat production.
set -euo pipefail

SITES="$HOME/domains"
PRODUCTION="$SITES/wssmanagement.com/smackchat"
STAGING="$SITES/staging.wssmanagement.com/smackchat"

fail() {
  echo "$1" >&2
  exit 1
}

[[ "$(cd "$(dirname "$0")/.." && pwd -P)" == "$(cd "$STAGING" && pwd -P)" ]] || fail "Run this from the staging folder."
[[ -f "$PRODUCTION/.env" && -f "$STAGING/.env" ]] || fail "A .env is missing."

setting() {
  php -r '
    require $argv[1]."/vendor/autoload.php";
    echo Dotenv\Dotenv::parse(file_get_contents($argv[2]."/.env"))[$argv[3]] ?? "";
  ' "$STAGING" "$1" "$2"
}

FROM="$(setting "$PRODUCTION" DB_DATABASE)"
TO="$(setting "$STAGING" DB_DATABASE)"

[[ -n "$FROM" && -n "$TO" && "$FROM" != "$TO" ]] || fail "Staging must have a database of its own."
[[ "$TO" == *staging* ]] || fail "The name of the staging database must say staging."
[[ "$(setting "$STAGING" APP_URL)" == "https://staging."* ]] || fail "APP_URL here is not the staging address."
[[ -z "$(setting "$STAGING" R2_ACCESS_KEY_ID)" ]] || fail "Staging must not have the R2 keys of production."

umask 077
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

login() {
  {
    echo "[client]"
    echo "host=127.0.0.1"
    echo "user=\"$(setting "$1" DB_USERNAME)\""
    echo "password=\"$(setting "$1" DB_PASSWORD)\""
  } > "$2"
}
login "$PRODUCTION" "$WORK/from.cnf"
login "$STAGING" "$WORK/to.cnf"

# Their tables are made, and stay empty.
LEFT_OUT=(
  sessions personal_access_tokens password_reset_tokens registration_challenges invitations
  cache cache_locks jobs job_batches failed_jobs
  push_subscriptions device_push_tokens call_signals
  storage_buckets stale_files attachment_uploads assistant_settings
)
IGNORE=()
for table in "${LEFT_OUT[@]}"; do
  IGNORE+=("--ignore-table=$FROM.$table")
done

DUMP=(mysqldump --defaults-extra-file="$WORK/from.cnf" --single-transaction --quick --no-tablespaces --skip-add-locks)
LOAD=(mysql --defaults-extra-file="$WORK/to.cnf" "$TO")

cd "$STAGING"
# The scheduler rests while the app is down. If anything below fails, it stays down.
php artisan down --retry=30
php artisan db:wipe --force

"${DUMP[@]}" --no-data "$FROM" | "${LOAD[@]}"
# Ably keys are taken out in the same session, before anything can use them.
{
  "${DUMP[@]}" --no-create-info "${IGNORE[@]}" "$FROM"
  echo "UPDATE workspaces SET ably_key = NULL;"
} | "${LOAD[@]}"

php artisan migrate --force
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan up

echo "Staging has a copy of production. Everyone signs in there with their usual password."
