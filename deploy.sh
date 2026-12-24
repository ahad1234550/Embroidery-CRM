#!/bin/bash
# Updates the live website from GitHub. Run it on the server, in the project folder:  bash deploy.sh
# Order: verified backup, maintenance page, code, packages, database, caches. It stops at the first problem.
set -euo pipefail
cd "$(dirname "$0")"

run() {
    # The host's PHP command line forbids proc_open, which Composer and artisan need; this lifts it for these commands only.
    "${PHP:-php}" -d disable_functions= "$@"
}
COMPOSER_BIN="${COMPOSER_BIN:-$(command -v composer2 || command -v composer)}"

[ -f .env ] || { echo "STOPPED: there is no .env file here."; exit 1; }
if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
    echo "STOPPED: files were changed directly on the server. Nothing was updated. Changed files:"
    git status --short --untracked-files=no
    exit 1
fi

git fetch --quiet origin main
before=$(git rev-parse HEAD)
after=$(git rev-parse origin/main)
if [ "$before" = "$after" ] && [ "${1:-}" != "--force" ]; then
    echo "Already up to date ($(git log -1 --format='%h %s')). Use --force to run every step again."
    exit 0
fi
git merge-base --is-ancestor "$before" "$after" || { echo "STOPPED: the server has a version that is not on GitHub."; exit 1; }

echo "1/5 Backup"
run artisan embroidery:backup
failed() {
    echo
    echo "FAILED. The site is still showing the maintenance page. The previous version was $before."
    echo "Fix the problem and run: bash deploy.sh --force"
}
trap failed ERR
run artisan down --retry=30
echo "2/5 Code"
git merge --ff-only --quiet origin/main
echo "3/5 Packages"
run "$COMPOSER_BIN" install --no-dev --optimize-autoloader --no-interaction --quiet
echo "4/5 Database"
run artisan migrate --force
echo "5/5 Caches"
run artisan optimize
run artisan up
trap - ERR
echo "DONE: $(git log -1 --format='%h %s')"
