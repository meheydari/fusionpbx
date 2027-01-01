#!/usr/bin/env bash

set -Eeuo pipefail

readonly SCRIPT_NAME="$(basename "$0")"
readonly REQUIRED_BRANCH="5.1"
readonly DEFAULT_APP_DIR="/var/www/fusionpbx"
readonly DEFAULT_DB_NAME="fusionpbx"
readonly DEFAULT_REMOTE="origin"
readonly FONIK_APP_UUID="a8bc49c2-cf17-4a68-a796-3031a059ddbf"

TEMP_FILES=()
BACKUP_DIR=""
START_COMMIT=""
TARGET_COMMIT=""

log() {
	printf '\n[%s] %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*"
}

fail() {
	printf '\nERROR: %s\n' "$*" >&2
	exit 1
}

cleanup() {
	local path
	for path in "${TEMP_FILES[@]:-}"; do
		[[ -n "$path" && -e "$path" ]] || continue
		if command -v shred >/dev/null 2>&1; then
			shred -u "$path" || unlink "$path" || true
		else
			unlink "$path" || true
		fi
	done
	unset FONIK_ADMIN_API_KEY || true
}

trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

usage() {
	cat <<'EOF'
Interactive FusionPBX 5.1 and Fonik Add-ons updater.

Usage:
  ./update_5_1.sh
  ./update_5_1.sh --help

Run this script as the operating-system user that owns the FusionPBX Git
checkout. The script uses sudo only for backups, PostgreSQL, and PHP-FPM reload.
It never runs FusionPBX App Defaults, Menu Defaults, Permission Defaults, or
Upgrade Schema.
EOF
}

if [[ "${1:-}" == "--help" || "${1:-}" == "-h" ]]; then
	usage
	exit 0
fi
[[ $# -eq 0 ]] || fail "Unknown argument: $1"

prompt_default() {
	local __name="$1"
	local label="$2"
	local default_value="$3"
	local value
	read -r -p "$label [$default_value]: " value
	printf -v "$__name" '%s' "${value:-$default_value}"
}

prompt_optional() {
	local __name="$1"
	local label="$2"
	local default_value="$3"
	local value
	if [[ -n "$default_value" ]]; then
		read -r -p "$label [$default_value] (برای خالی‌کردن - وارد کنید): " value
		if [[ "$value" == "-" ]]; then
			value=""
		elif [[ -z "$value" ]]; then
			value="$default_value"
		fi
	else
		read -r -p "$label [اختیاری، Enter برای خالی]: " value
	fi
	printf -v "$__name" '%s' "$value"
}

confirm() {
	local answer
	read -r -p "$1 [y/N]: " answer
	[[ "$answer" =~ ^[Yy]$ ]]
}

require_command() {
	command -v "$1" >/dev/null 2>&1 || fail "Required command not found: $1"
}

validate_no_newline() {
	local label="$1"
	local value="$2"
	[[ "$value" != *$'\n'* && "$value" != *$'\r'* ]] || fail "$label must not contain a newline."
}

validate_optional_url() {
	local label="$1"
	local value="$2"
	[[ -z "$value" || "$value" =~ ^https?://[^[:space:]]+$ ]] || fail "$label must be empty or a valid HTTP(S) URL."
}

sql_literal() {
	local value="$1"
	value=${value//\'/\'\'}
	printf "'%s'" "$value"
}

write_setting_update() {
	local file="$1"
	local subcategory="$2"
	local setting_name="$3"
	local value="$4"
	cat >>"$file" <<SQL
UPDATE v_default_settings
SET default_setting_value = $(sql_literal "$value"),
    default_setting_enabled = TRUE,
    update_date = CURRENT_TIMESTAMP
WHERE default_setting_category = 'fonik_addons'
  AND default_setting_subcategory = $(sql_literal "$subcategory")
  AND default_setting_name = $(sql_literal "$setting_name");
SQL
}

log "مرحله ۱ از ۸: پیش‌نیازها"
for command_name in git sudo psql pg_dump pg_restore tar curl php find xargs awk grep mktemp; do
	require_command "$command_name"
done

sudo -v

prompt_default APP_DIR "مسیر FusionPBX" "$DEFAULT_APP_DIR"
prompt_default DB_NAME "نام دیتابیس PostgreSQL" "$DEFAULT_DB_NAME"
prompt_default GIT_REMOTE "نام Git remote" "$DEFAULT_REMOTE"

[[ -d "$APP_DIR/.git" ]] || fail "Git checkout not found at $APP_DIR"
cd "$APP_DIR"

CURRENT_BRANCH="$(git branch --show-current)"
[[ "$CURRENT_BRANCH" == "$REQUIRED_BRANCH" ]] || fail "Current branch is '$CURRENT_BRANCH'; expected '$REQUIRED_BRANCH'."

if [[ -n "$(git status --porcelain)" ]]; then
	git status --short >&2
	fail "The Git working tree is not clean. Review local changes before running the updater."
fi

START_COMMIT="$(git rev-parse HEAD)"
printf 'Branch: %s\nCurrent commit: %s\n' "$CURRENT_BRANCH" "$START_COMMIT"

log "مرحله ۲ از ۸: دریافت تنظیمات Fonik"
prompt_default FONIK_BASE_URL "آدرس API فونیک" "http://172.22.100.20:8000/api/call/"
[[ "$FONIK_BASE_URL" == */ ]] || FONIK_BASE_URL="${FONIK_BASE_URL}/"
[[ "$FONIK_BASE_URL" =~ ^https?://[^[:space:]]+/$ ]] || fail "Fonik API URL must be HTTP(S), contain no spaces, and end with /."

read -r -s -p "Fonik Admin API Key: " FONIK_ADMIN_API_KEY
echo
read -r -s -p "تکرار Admin API Key: " FONIK_ADMIN_API_KEY_CONFIRM
echo
[[ -n "$FONIK_ADMIN_API_KEY" ]] || fail "Admin API Key must not be empty."
[[ "$FONIK_ADMIN_API_KEY" == "$FONIK_ADMIN_API_KEY_CONFIRM" ]] || fail "The two API keys do not match."
unset FONIK_ADMIN_API_KEY_CONFIRM
validate_no_newline "Admin API Key" "$FONIK_ADMIN_API_KEY"

prompt_default CONNECT_TIMEOUT "مهلت اتصال API به ثانیه" "5"
prompt_default REQUEST_TIMEOUT "مهلت کل درخواست API به ثانیه" "15"
[[ "$CONNECT_TIMEOUT" =~ ^[0-9]+$ && "$CONNECT_TIMEOUT" -ge 1 && "$CONNECT_TIMEOUT" -le 60 ]] || fail "Connect timeout must be between 1 and 60."
[[ "$REQUEST_TIMEOUT" =~ ^[0-9]+$ && "$REQUEST_TIMEOUT" -ge "$CONNECT_TIMEOUT" && "$REQUEST_TIMEOUT" -le 300 ]] || fail "Request timeout must be between connect timeout and 300."

printf '\nآدرس مستندات را وارد کنید. مقدار {domain} با دامنه tenant جایگزین می‌شود.\n'
prompt_optional COMPANY_DOC_URL "مستندات تنظیمات شرکت" ""
prompt_optional CLICK_DOC_URL "مستندات کلیک برای تماس" ""
prompt_optional POPUP_DOC_URL "مستندات پاپ‌آپ" "https://{domain}/docs/Pop-up.pdf"
prompt_optional CALLBACK_DOC_URL "مستندات تماس بازگشتی" ""
prompt_optional GATEWAY_DOC_URL "مستندات همگام‌سازی درگاه‌ها" ""
prompt_optional RECORD_DOC_URL "مستندات اعلان رکورد تماس" "https://{domain}/docs/record-notify.pdf"
prompt_optional SECURE_DOC_URL "مستندات تماس امن" "https://{domain}/docs/security-call.pdf"
prompt_optional CAMPAIGN_DOC_URL "مستندات کمپین تماس" ""

validate_optional_url "Company documentation URL" "$COMPANY_DOC_URL"
validate_optional_url "Click to Call documentation URL" "$CLICK_DOC_URL"
validate_optional_url "Popup documentation URL" "$POPUP_DOC_URL"
validate_optional_url "Callback documentation URL" "$CALLBACK_DOC_URL"
validate_optional_url "Gateway documentation URL" "$GATEWAY_DOC_URL"
validate_optional_url "Recording documentation URL" "$RECORD_DOC_URL"
validate_optional_url "Secure Call documentation URL" "$SECURE_DOC_URL"
validate_optional_url "Call Campaign documentation URL" "$CAMPAIGN_DOC_URL"

printf '\nخلاصه تنظیمات:\n'
printf '  App directory: %s\n' "$APP_DIR"
printf '  Database: %s\n' "$DB_NAME"
printf '  Git: %s/%s\n' "$GIT_REMOTE" "$REQUIRED_BRANCH"
printf '  API URL: %s\n' "$FONIK_BASE_URL"
printf '  Admin API Key: [hidden, %s characters]\n' "${#FONIK_ADMIN_API_KEY}"
printf '  Timeouts: connect=%ss request=%ss\n' "$CONNECT_TIMEOUT" "$REQUEST_TIMEOUT"
confirm "ادامه داده شود؟" || fail "Cancelled by user."

log "مرحله ۳ از ۸: بررسی Git و اتصال API"
git fetch --prune "$GIT_REMOTE" "$REQUIRED_BRANCH"
TARGET_COMMIT="$(git rev-parse "$GIT_REMOTE/$REQUIRED_BRANCH")"
git merge-base --is-ancestor "$START_COMMIT" "$TARGET_COMMIT" || fail "Current commit is not an ancestor of $GIT_REMOTE/$REQUIRED_BRANCH; fast-forward is unsafe."
printf 'Target commit: %s\nCommits to install: %s\n' "$TARGET_COMMIT" "$(git rev-list --count "$START_COMMIT..$TARGET_COMMIT")"
git diff --shortstat "$START_COMMIT..$TARGET_COMMIT" || true

API_RESPONSE_FILE="$(mktemp /tmp/fonik-api-check.XXXXXX)"
TEMP_FILES+=("$API_RESPONSE_FILE")
chmod 600 "$API_RESPONSE_FILE"
HTTP_CODE="$(curl --silent --show-error \
	--connect-timeout "$CONNECT_TIMEOUT" \
	--max-time "$REQUEST_TIMEOUT" \
	--output "$API_RESPONSE_FILE" \
	--write-out '%{http_code}' \
	--header "ADMIN-API-KEY: $FONIK_ADMIN_API_KEY" \
	--header 'Accept: application/json' \
	"${FONIK_BASE_URL}company/")" || fail "Could not connect to the Fonik API."
[[ "$HTTP_CODE" =~ ^2[0-9][0-9]$ ]] || fail "Fonik API returned HTTP $HTTP_CODE. Response body was not printed because it may contain API keys."
printf 'Fonik API check: HTTP %s\n' "$HTTP_CODE"

log "مرحله ۴ از ۸: بکاپ"
BACKUP_DIR="/var/backups/fusionpbx-before-5.1-$(date +%Y%m%d-%H%M%S)"
sudo mkdir -p "$BACKUP_DIR"
sudo chmod 700 "$BACKUP_DIR"

sudo -u postgres pg_dump --format=custom "$DB_NAME" | sudo tee "$BACKUP_DIR/fusionpbx.dump" >/dev/null
sudo pg_restore --list "$BACKUP_DIR/fusionpbx.dump" >/dev/null
sudo tar --exclude='./.git' -czf "$BACKUP_DIR/fusionpbx-files.tar.gz" -C "$APP_DIR" .
printf '%s\n' "$START_COMMIT" | sudo tee "$BACKUP_DIR/start-commit.txt" >/dev/null
sudo ls -lh "$BACKUP_DIR"

log "مرحله ۵ از ۸: Fast-forward شاخه ۵.۱"
git pull --ff-only "$GIT_REMOTE" "$REQUIRED_BRANCH"
[[ "$(git rev-parse HEAD)" == "$TARGET_COMMIT" ]] || fail "HEAD does not match the fetched target commit."

INSTALL_SQL="$APP_DIR/app/fonik_addons/sql/postgresql/install.sql"
TEST_FILE="$APP_DIR/app/fonik_addons/tests/fonik_addons_validator_test.php"
[[ -f "$INSTALL_SQL" && -f "$TEST_FILE" ]] || fail "Fonik Add-ons files were not installed by Git."

find "$APP_DIR/app/fonik_addons" -type f -name '*.php' -print0 | xargs -0 -n1 php -l >/dev/null
php "$TEST_FILE"

log "مرحله ۶ از ۸: نصب محدود دیتابیس Fonik"
sudo -u postgres psql \
	--set ON_ERROR_STOP=1 \
	--dbname "$DB_NAME" \
	--file "$INSTALL_SQL"

CONFIG_SQL="$(mktemp /tmp/fonik-default-settings.XXXXXX.sql)"
TEMP_FILES+=("$CONFIG_SQL")
chmod 600 "$CONFIG_SQL"
cat >"$CONFIG_SQL" <<'SQL'
BEGIN;
SQL

write_setting_update "$CONFIG_SQL" "enabled" "boolean" "false"
write_setting_update "$CONFIG_SQL" "api_base_url" "text" "$FONIK_BASE_URL"
write_setting_update "$CONFIG_SQL" "admin_api_key" "text" "$FONIK_ADMIN_API_KEY"
write_setting_update "$CONFIG_SQL" "connect_timeout" "numeric" "$CONNECT_TIMEOUT"
write_setting_update "$CONFIG_SQL" "request_timeout" "numeric" "$REQUEST_TIMEOUT"
write_setting_update "$CONFIG_SQL" "company_documentation_url" "text" "$COMPANY_DOC_URL"
write_setting_update "$CONFIG_SQL" "click_to_call_documentation_url" "text" "$CLICK_DOC_URL"
write_setting_update "$CONFIG_SQL" "popup_documentation_url" "text" "$POPUP_DOC_URL"
write_setting_update "$CONFIG_SQL" "callback_documentation_url" "text" "$CALLBACK_DOC_URL"
write_setting_update "$CONFIG_SQL" "gateway_sync_documentation_url" "text" "$GATEWAY_DOC_URL"
write_setting_update "$CONFIG_SQL" "recording_notify_documentation_url" "text" "$RECORD_DOC_URL"
write_setting_update "$CONFIG_SQL" "secure_call_documentation_url" "text" "$SECURE_DOC_URL"
write_setting_update "$CONFIG_SQL" "campaign_documentation_url" "text" "$CAMPAIGN_DOC_URL"

cat >>"$CONFIG_SQL" <<'SQL'
COMMIT;

SELECT
  default_setting_subcategory,
  CASE
    WHEN default_setting_subcategory = 'admin_api_key' THEN '[configured]'
    ELSE default_setting_value
  END AS configured_value,
  default_setting_enabled
FROM v_default_settings
WHERE default_setting_category = 'fonik_addons'
ORDER BY default_setting_order;
SQL

sudo -u postgres psql \
	--set ON_ERROR_STOP=1 \
	--dbname "$DB_NAME" <"$CONFIG_SQL"

log "مرحله ۷ از ۸: کنترل نتیجه"
VERIFY_OUTPUT="$(sudo -u postgres psql --tuples-only --no-align --dbname "$DB_NAME" <<SQL
SELECT COUNT(*) FROM v_permissions WHERE application_uuid = '$FONIK_APP_UUID';
SELECT COUNT(*) FROM v_default_settings WHERE default_setting_category = 'fonik_addons';
SELECT COUNT(DISTINCT uuid) FROM v_menu_items WHERE uuid IN (
  '929a8d95-1ddb-4400-9a12-6d94b461ec66',
  'b0af7bb9-c86a-4252-9ce0-ecd8488d895b',
  'db0eefde-f64b-408f-ae9f-789fc24fca1a',
  '94b4cce1-a6c4-4918-a631-0252bfb18957',
  '44903cd9-a1e4-45ab-a004-f24b8bdd9061',
  '161ebc6f-fea1-4a57-8897-2804ab28085d',
  '5fe78340-7118-4db7-8952-e45e3b7046f7',
  'be128886-1fe0-4c3d-9a52-2535c40a0bdd',
  'c39ae718-ab18-4656-9492-79b145acd26c'
);
SQL
)"
mapfile -t VERIFY_COUNTS <<<"$VERIFY_OUTPUT"
[[ "${VERIFY_COUNTS[0]:-}" == "13" ]] || fail "Expected 13 Fonik permissions; found ${VERIFY_COUNTS[0]:-unknown}."
[[ "${VERIFY_COUNTS[1]:-}" == "13" ]] || fail "Expected 13 Fonik default settings; found ${VERIFY_COUNTS[1]:-unknown}."
[[ "${VERIFY_COUNTS[2]:-}" == "9" ]] || fail "Expected 9 Fonik menu items; found ${VERIFY_COUNTS[2]:-unknown}."

STORED_API_URL="$(sudo -u postgres psql --tuples-only --no-align --dbname "$DB_NAME" --command "SELECT default_setting_value FROM v_default_settings WHERE default_setting_category='fonik_addons' AND default_setting_subcategory='api_base_url' AND default_setting_name='text';")"
STORED_API_KEY_LENGTH="$(sudo -u postgres psql --tuples-only --no-align --dbname "$DB_NAME" --command "SELECT length(default_setting_value) FROM v_default_settings WHERE default_setting_category='fonik_addons' AND default_setting_subcategory='admin_api_key' AND default_setting_name='text';")"
[[ "$STORED_API_URL" == "$FONIK_BASE_URL" ]] || fail "Stored API URL does not match the requested value."
[[ "$STORED_API_KEY_LENGTH" == "${#FONIK_ADMIN_API_KEY}" ]] || fail "Stored API key length does not match the supplied key."

php "$TEST_FILE"
[[ -z "$(git status --porcelain)" ]] || fail "Git working tree changed during deployment."

log "مرحله ۸ از ۸: Reload اختیاری PHP-FPM"
PHP_FPM_SERVICE="$(systemctl list-units --type=service --state=running --no-legend 2>/dev/null | awk '/php.*fpm/ {print $1; exit}')"
if [[ -n "$PHP_FPM_SERVICE" ]]; then
	if confirm "سرویس $PHP_FPM_SERVICE با reload بازخوانی شود؟"; then
		sudo systemctl reload "$PHP_FPM_SERVICE"
		printf 'Reloaded: %s\n' "$PHP_FPM_SERVICE"
	fi
else
	printf 'PHP-FPM service was not detected; no service was reloaded.\n'
fi

printf '\n========================================\n'
printf 'آپدیت با موفقیت انجام شد.\n'
printf 'Start commit: %s\n' "$START_COMMIT"
printf 'Final commit: %s\n' "$(git rev-parse HEAD)"
printf 'Backup: %s\n' "$BACKUP_DIR"
printf 'Permissions: 13 | Default settings: 13 | Menu items: 9\n'
printf 'Default tenant state: disabled\n'
printf 'اکنون از FusionPBX خارج و دوباره وارد شوید.\n'
printf 'برای tenant موردنظر، شرکت و دسترسی سرویس‌ها را از صفحه تنظیمات شرکت ثبت کنید.\n'
printf '========================================\n'
