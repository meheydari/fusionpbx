#!/usr/bin/env bash

set -Eeuo pipefail

usage() {
	cat <<'EOF'
Usage: bash upgrade_existing_5_1.sh [APP_DIR] [DB_NAME] [PHP_FPM_SERVICE]

Defaults: /var/www/fusionpbx, fusionpbx, auto-detect one active PHP-FPM service.
Run as the owner of the active FusionPBX Git checkout, with sudo access.
Updates origin/5.1, installs Fonik database entries, and reloads PHP-FPM.
Existing API settings are preserved. This updater assumes a backup already exists.
EOF
}

fail() {
	printf 'ERROR: %s\n' "$*" >&2
	exit 1
}

if [[ "${1:-}" == --help || "${1:-}" == -h ]]; then
	usage
	exit 0
fi
(( $# <= 3 )) || fail 'Too many arguments. See --help.'

app_dir="${1:-/var/www/fusionpbx}"
db_name="${2:-fusionpbx}"
php_fpm="${3:-}"

cd "$app_dir"
[[ "$(git rev-parse --show-toplevel)" == "$(pwd -P)" ]] || fail 'Use the active FusionPBX checkout root.'
[[ "$(git branch --show-current)" == '5.1' ]] || fail 'The checkout must be on branch 5.1.'
if [[ -n "$(git status --porcelain --untracked-files=no)" ]]; then
	git status --short >&2
	fail 'Tracked local changes must be reviewed before upgrading.'
fi

if [[ -z "$php_fpm" ]]; then
	php_fpm="$(systemctl list-units --type=service --state=running --no-legend --plain |
		awk '$1 ~ /^php([0-9.]+)?-fpm\.service$/ {print $1}')"
	[[ -n "$php_fpm" && "$php_fpm" != *$'\n'* ]] || fail 'Specify the active PHP-FPM service as the third argument.'
fi
systemctl is-active --quiet "$php_fpm" || fail "Service is not active: $php_fpm"
sudo -v
sudo -u postgres psql -X -v ON_ERROR_STOP=1 --dbname "$db_name" --command 'SELECT 1' >/dev/null

start="$(git rev-parse HEAD)"
git fetch origin refs/heads/5.1
target="$(git rev-parse FETCH_HEAD)"
git merge-base --is-ancestor "$start" "$target" || fail 'The local branch cannot be fast-forwarded to origin/5.1.'

# Refuse a target that predates this production updater.
git cat-file -e "$target:app/fonik_addons/scripts/upgrade_existing_5_1.sh" ||
	fail 'The fetched branch does not contain this updater.'

printf 'Checkout: %s\nDatabase: %s\nPHP-FPM: %s\nUpdate: %s -> %s\n' "$(pwd -P)" "$db_name" "$php_fpm" "$start" "$target"
read -r -p 'Apply this update? [y/N] ' answer
[[ "$answer" =~ ^[Yy]$ ]] || exit 0

git merge --ff-only "$target"
php app/fonik_addons/tests/fonik_addons_validator_test.php
sudo -u postgres psql -X -v ON_ERROR_STOP=1 --dbname "$db_name" \
	--file app/fonik_addons/sql/postgresql/install.sql

sudo systemctl reload "$php_fpm"
systemctl is-active --quiet "$php_fpm" || fail "Service is not active after reload: $php_fpm"
printf 'Installed commit: %s\n' "$(git rev-parse HEAD)"
