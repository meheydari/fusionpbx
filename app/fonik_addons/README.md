# Fonik Add-ons

This FusionPBX application manages Fonik services for the active tenant. Each service has an independent page, menu item, permission, and configurable documentation URL.

## Menu and permissions

The parent menu is `افزونه‌ها`. It and its service submenus remain visible to signed-in users so the feature is discoverable. A disabled tenant or a service page without the required permission returns HTTP 403 and shows a support contact message. Company settings remain visible only to superadmins. A superadmin can always open Company Settings, but service pages use the active tenant's configured admin permissions and are not bypassed by the superadmin role.

| Page | Permission | Scope |
|---|---|---|
| تنظیمات شرکت | `fonik_company_settings` | Global `superadmin` only |
| کلیک برای تماس | `fonik_click_to_call_manage` | Granted per domain |
| پاپ‌آپ تماس | `fonik_popup_manage` | Granted per domain |
| تماس بازگشتی - ورودی | `fonik_callback_incoming` | Granted per domain |
| تماس بازگشتی - خروجی | `fonik_callback_outgoing` | Granted per domain |
| تماس بازگشتی - بی‌پاسخ | `fonik_callback_missed` | Granted per domain |
| همگام‌سازی درگاه‌ها | `fonik_gateway_sync` | Granted per domain |
| اعلان رکورد تماس | `fonik_recording_notify_manage` | Granted per domain |
| تماس امن | `fonik_secure_call_manage` | Granted per domain |

Service permissions are deliberately not granted to the global `admin` group. A superadmin grants them to the active tenant from `تنظیمات شرکت`; `sql/postgresql/tenant_permissions.sql` remains available for deployment automation. Sign out and back in as the tenant admin after changing permissions.

Click to Call, Secure Call, and Call Campaigns have separate recording grants in Company Settings. Only tenants with the corresponding grant can choose to record. The campaign grant enables recording capability in Fonik, and the tenant chooses whether to record each campaign.

## Installation

1. Run `sql/postgresql/install.sql`. It is transactional, idempotent, and scoped to Fonik rows. Do not run FusionPBX App Defaults, Menu Defaults, or Permission Defaults.
2. Configure the shared `api_base_url` and `admin_api_key` values in Default Settings under `fonik_addons`, or use `sql/postgresql/configure.sql`.
3. Enable exactly one tenant with `sql/postgresql/tenant_toggle.sql`.
4. Grant that tenant's module permissions with `sql/postgresql/tenant_permissions.sql`.
5. Sign out and back in so FusionPBX rebuilds settings and permissions in the session.

## Documentation links

Set these shared HTTP(S) URLs in Default Settings. The `{domain}` placeholder is replaced with the active tenant domain. Popup, Recording Notify, and Secure Call also have tenant-domain defaults, so their download buttons work without per-tenant settings. A page hides its documentation button while its URL is empty or invalid.

- `company_documentation_url`
- `click_to_call_documentation_url`
- `popup_documentation_url`
- `callback_documentation_url`
- `gateway_sync_documentation_url`
- `recording_notify_documentation_url`
- `secure_call_documentation_url`

## Tenant-to-company mapping

The active FusionPBX `domain_name` is the immutable Fonik company domain. The application lists companies from Fonik and matches only the exact active domain; users cannot submit a company ID or another tenant domain. The Fonik API remains the source of truth and no duplicate local mapping table is maintained.

Only an authorized superadmin can create or update a company. Service pages remain unavailable until the active tenant company exists.

The company status is derived from its existence in the Fonik API. Creating a company always sends `is_active=true`; a successful response enables `fonik_addons.enabled`. Opening Company Settings also repairs a missing or stale disabled tenant flag when the company already exists. There is no separate company-status input in FusionPBX. After creation, the company name, domain, and ID are display-only; only tenant permissions can be changed. Click to Call and Secure Call expose the company's API key through an explicit modal with a copy action; the key is never added to URLs.

## Security behavior

- The tenant feature flag and module permissions apply to service pages for every user, including superadmins. Only Company Settings has a superadmin bypass.
- Every page validates its own permission; hiding a menu item is not treated as authorization.
- All mutations require a FusionPBX CSRF token.
- Tenant domain and company ID are derived server-side.
- API redirects are disabled and the admin API key is never included in user-facing errors.
- Documentation links accept only valid HTTP(S) URLs.
