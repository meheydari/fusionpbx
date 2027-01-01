<?php

declare(strict_types=1);

require_once dirname(__DIR__).'/resources/classes/fonik_addons_validator.php';
require_once dirname(__DIR__).'/resources/classes/fonik_campaign.php';

function assertSameValue(mixed $expected, mixed $actual, string $message): void
{
	if ($expected !== $actual) {
		fwrite(STDERR, "FAIL: {$message}\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
		exit(1);
	}
}

$campaignInput = [
	'name' => 'کمپین آزمایشی',
	'numbers' => "۰۹۱۲۰۰۰۰۰۰۰، 09120000001\n09120000002",
	'start_datetime' => '2027-01-15T10:00:15',
	'interval' => '۱۸۰',
	'gateway' => '۰۲۱۰۰۰۰۰۰۰۰',
	'queue_number' => '۸۰۰',
	'record_call' => 'true',
];
$campaign = FonikCampaign::validate($campaignInput, true);
assertSameValue(
	['شماره‌های مقصد نباید تکراری باشند.'],
	FonikCampaign::validate(array_replace($campaignInput, ['numbers' => '۰۹۱۲۰۰۰۰۰۰۰.09120000000']), true)['errors'],
	'Destination numbers must be unique after normalizing digits.'
);
assertSameValue([], $campaign['errors'], 'A valid campaign must be accepted.');
assertSameValue(['09120000000', '09120000001', '09120000002'], $campaign['payload']['numbers'], 'Keep number order and leading zeroes.');
assertSameValue(
	['09120000000', '09120000001', '09120000002'],
	FonikCampaign::validate(array_replace($campaignInput, ['numbers' => "٠٩١٢٠٠٠٠٠٠٠.09120000001 ۰۹۱۲۰۰۰۰۰۰۲"]), true)['payload']['numbers'],
	'Accept all supported digit sets and normalize bulk input.'
);
foreach (['+989120000000', '02100000000', '0912000000', '091200000000', '0912000000a', '09120000000, 02100000000'] as $invalidNumbers) {
	assertSameValue([], FonikCampaign::validate(array_replace($campaignInput, ['numbers' => $invalidNumbers]), true)['payload'], 'Reject the entire list when a destination is invalid.');
}
assertSameValue('2027-01-15T10:00:15+03:30', $campaign['payload']['start_datetime'], 'Preserve seconds and send the Tehran offset.');
assertSameValue(1, count(FonikCampaign::validate($campaignInput, false)['errors']), 'Reject recording when the company lacks permission.');
assertSameValue(1, count(FonikCampaign::validate(array_replace($campaignInput, ['interval' => '0']), true)['errors']), 'Reject a zero interval.');
assertSameValue(1, count(FonikCampaign::validate(array_replace($campaignInput, ['start_datetime' => '2027-02-30T10:00']), true)['errors']), 'Reject an invalid calendar date.');

$destinations = ['gateways' => ['02100000000' => 'Trunk'], 'queues' => [800 => ['name' => 'Support', 'operators' => 3]]];
$planInput = ['end_time' => '10:10', 'concurrency' => '4', 'responding_operators' => '2', 'max_duration' => '220'];
$plan = FonikCampaign::validatePlan($planInput, $campaign, $destinations);
assertSameValue([], $plan['errors'], 'A valid schedule should reach the API.');
assertSameValue(3, $plan['capacity'], 'Count whole effective intervals and use the queue count as the agent limit.');
assertSameValue(4, $plan['payload']['concurrency'], 'Send the requested concurrency as an integer.');
assertSameValue('2027-01-15T10:10:00+03:30', $plan['payload']['end_datetime'], 'Send the same-day end time with the Tehran offset.');
assertSameValue('2027-01-15T10:00:15+03:30', $plan['last'], 'All destinations in the first batch have the same dispatch time.');
assertSameValue(1, count(FonikCampaign::validatePlan(array_replace($planInput, ['end_time' => '09:59']), $campaign, $destinations)['errors']), 'Reject an end time that would fall on the following day.');
assertSameValue(1, count(FonikCampaign::validatePlan(array_replace($planInput, ['responding_operators' => '4']), $campaign, $destinations)['errors']), 'Reject more responding operators than assigned operators.');
assertSameValue(1, count(FonikCampaign::validatePlan($planInput, $campaign, array_replace($destinations, ['gateways' => []]))['errors']), 'Reject a gateway outside the tenant choices.');
assertSameValue(0, FonikCampaign::validatePlan(array_replace($planInput, ['max_duration' => '420']), $campaign, $destinations)['capacity'], 'A partial effective interval does not fit a batch.');
assertSameValue(['حداکثر تعداد شماره‌های مجاز 1 است.'], FonikCampaign::validatePlan(array_replace($planInput, ['concurrency' => '1']), $campaign, $destinations)['errors'], 'Reject a list over capacity when requested concurrency is the smaller limit.');
$exampleCampaign = FonikCampaign::validate(array_replace($campaignInput, ['start_datetime' => '2027-01-15T08:00', 'interval' => '120']), true);
$exampleDestinations = array_replace($destinations, ['queues' => [800 => ['name' => 'Support', 'operators' => 10]]]);
$examplePlan = array_replace($planInput, ['end_time' => '17:00', 'concurrency' => '5', 'responding_operators' => '4', 'max_duration' => '180']);
assertSameValue(540, FonikCampaign::validatePlan($examplePlan, $exampleCampaign, $exampleDestinations)['capacity'], 'The provided 10-agent, 5-concurrent example allows exactly 540 destinations.');

if (!function_exists('if_group')) {
	function if_group(string $group): bool
	{
		foreach ($_SESSION['groups'] ?? [] as $assignedGroup) {
			if (($assignedGroup['group_name'] ?? '') === $group) {
				return true;
			}
		}

		return false;
	}
}

if (!function_exists('permission_exists')) {
	function permission_exists(string $permission): bool
	{
		return ($_SESSION['permissions'][$permission] ?? false) === true;
	}
}

if (!class_exists('token')) {
	class token
	{
		/** @return array{name: string, hash: string} */
		public function create(string $key): array
		{
			return ['name' => 'csrf-name', 'hash' => 'csrf-hash'];
		}
	}
}

if (!function_exists('escape')) {
	function escape(mixed $value): string
	{
		return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
	}
}

if (!function_exists('uuid')) {
	function uuid(): string
	{
		return '11111111-1111-4111-8111-111111111111';
	}
}

if (!class_exists('database')) {
	class database
	{
		/** @var list<string> */
		public static array $executedSql = [];
		/** @var list<array<string, mixed>> */
		public static array $selectedRows = [];

		public function execute(string $sql, array $parameters = []): array|false
		{
			self::$executedSql[] = $sql.'|'.json_encode($parameters);

			return [];
		}

		public function select(string $sql, array $parameters = [], string $returnType = 'all'): array
		{
			return $returnType === 'row' ? (self::$selectedRows[0] ?? []) : self::$selectedRows;
		}
	}
}

$click = FonikAddonsValidator::clickToCall(['enabled' => 'true']);
assertSameValue(true, $click['enabled'], 'Click to Call enabled must be normalized to boolean.');
assertSameValue(false, $click['has_record'], 'Missing has_record must be false.');

$validPopup = FonikAddonsValidator::popup([
	'enabled' => 'true',
	'popup_type' => 'api',
	'api_url' => 'https://example.com/popup',
	'api_key_popup' => 'tenant-key',
	'api_key_popup_label' => 'apikey',
	'direction' => 'both',
	'api_method' => 'post',
	'external_number' => 'true',
	'external_number_label' => 'number',
	'internal_number' => 'true',
	'internal_number_label' => 'extension',
]);
assertSameValue([], $validPopup['errors'], 'A complete Popup payload must be accepted.');
assertSameValue('API', $validPopup['payload']['popup_type'], 'Popup type must be normalized.');
assertSameValue(null, $validPopup['payload']['ws_url'], 'Unused Popup URL must be null.');

$invalidPopup = FonikAddonsValidator::popup([
	'popup_type' => 'SOCKET',
	'api_key_popup' => '',
	'api_key_popup_label' => '',
	'external_number' => 'true',
]);
assertSameValue(true, count($invalidPopup['errors']) >= 4, 'Popup validation must enforce URL, key, labels, and two selected fields.');

foreach ([60, 120, 240, 1440] as $minutes) {
	$validCallback = FonikAddonsValidator::callback(['callback_ttl_minutes' => (string) $minutes]);
	assertSameValue([], $validCallback['errors'], 'A documented Callback TTL must be accepted.');
	assertSameValue($minutes, $validCallback['payload']['callback_ttl_minutes'], 'Callback TTL must be sent as an integer.');
	assertSameValue(false, array_key_exists('callback_check_range', $validCallback['payload']), 'The old Callback field must be omitted.');
}

foreach (['30', '90', '2880', '120x', '120.5', '', null, ['120']] as $invalidTtl) {
	$invalidCallback = FonikAddonsValidator::callback(['callback_ttl_minutes' => $invalidTtl]);
	assertSameValue(1, count($invalidCallback['errors']), 'Invalid Callback TTL must be rejected.');
}

$restrictedCallback = FonikAddonsValidator::callback(
	['callback_ttl_minutes' => '60', 'has_in_call_back' => 'true'],
	['has_in_call_back'],
	['has_out_call_back' => true, 'has_normal_call_back' => true]
);
assertSameValue(true, $restrictedCallback['payload']['has_in_call_back'], 'Granted Callback option must be editable.');
assertSameValue(true, $restrictedCallback['payload']['has_out_call_back'], 'Unauthorized Callback option must retain its current value.');

$privateCallOptions = [60 => '1 hour', 360 => '6 hours'];
$secureCall = FonikAddonsValidator::secureCall(['enabled' => 'true', 'callback_ttl_minutes' => '360'], $privateCallOptions);
assertSameValue([], $secureCall['errors'], 'Private Call must accept new TTL choices returned by the API.');
assertSameValue(
	['enabled' => true, 'has_record' => false, 'callback_ttl_minutes' => 360],
	$secureCall['payload'],
	'Private Call must send the chosen TTL and preserve the existing checkbox handling.'
);
$invalidSecureCall = FonikAddonsValidator::secureCall(['callback_ttl_minutes' => '120'], $privateCallOptions);
assertSameValue(1, count($invalidSecureCall['errors']), 'Private Call must reject options missing from the API response.');

$recordingNotify = FonikAddonsValidator::recordingNotify([
	'enabled' => 'true',
	'delivery_type' => 'webhook',
	'webhook_url' => 'https://example.com/recording',
	'webhook_method' => 'post',
	'call_id' => 'true',
	'call_id_label' => 'call_id',
]);
assertSameValue([], $recordingNotify['errors'], 'A valid Recording Notify payload must be accepted.');
assertSameValue('WEBHOOK', $recordingNotify['payload']['delivery_type'], 'Recording delivery type must be normalized.');

require_once dirname(__DIR__).'/resources/classes/fonik_addons_page.php';
$ttlSelect = FonikAddonsPage::callbackTtlSelect([60 => '1 hour', 360 => '<6 hours>'], 360);
assertSameValue(
	true,
	str_contains($ttlSelect, 'name="callback_ttl_minutes"') && str_contains($ttlSelect, 'value="360" selected="selected">&lt;6 hours&gt;'),
	'The timeout control must select the saved choice and escape API labels.'
);
$localizedTtlSelect = FonikAddonsPage::callbackTtlSelect(
	[60 => '1 hour', 120 => '2 hours', 240 => '4 hours', 1440 => '1 day'],
	120,
	FonikAddonsValidator::CALLBACK_TTL_OPTIONS
);
assertSameValue(
	true,
	str_contains($localizedTtlSelect, 'value="60">۱ ساعت</option>') &&
	str_contains($localizedTtlSelect, 'value="120" selected="selected">۲ ساعت</option>') &&
	str_contains($localizedTtlSelect, 'value="240">۴ ساعت</option>') &&
	str_contains($localizedTtlSelect, 'value="1440">۱ روز</option>'),
	'The Private Call timeout control must replace standard API labels with Persian labels.'
);
assertSameValue(
	true,
	str_contains(FonikAddonsPage::callbackTtlSelect($privateCallOptions, 30), 'value="" selected="selected" disabled="disabled"'),
	'The timeout control must require an explicit choice when the old value is unsupported.'
);
$pageReflection = new ReflectionClass(FonikAddonsPage::class);
$accessDeniedMessage = $pageReflection->getReflectionConstant('ACCESS_DENIED_MESSAGE');
assertSameValue(
	true,
	$accessDeniedMessage !== false && str_contains((string) $accessDeniedMessage->getValue(), 'با پشتیبانی تماس بگیرید'),
	'The access denied page must direct users to support.'
);
$_SESSION['fonik_addons']['enabled']['boolean'] = 'true';
assertSameValue(true, FonikAddonsPage::featureEnabled(), 'The tenant feature flag must accept a true boolean setting.');
$_SESSION['fonik_addons']['enabled']['boolean'] = 'false';
assertSameValue(false, FonikAddonsPage::featureEnabled(), 'The tenant feature flag must reject a false boolean setting.');
$_SESSION['groups'] = [['group_name' => 'admin']];
assertSameValue(false, FonikAddonsPage::tenantAvailableToCurrentUser(), 'A regular user must not bypass a disabled tenant.');
$_SESSION['groups'] = [['group_name' => 'superadmin']];
assertSameValue(true, FonikAddonsPage::tenantAvailableToCurrentUser(), 'A superadmin must bypass a disabled tenant.');
$_SESSION['domain_uuid'] = '22222222-2222-4222-8222-222222222222';
$_SESSION['permissions'] = ['fonik_click_to_call_manage' => true];
database::$selectedRows = [];
assertSameValue(false, FonikAddonsPage::hasServiceAccess('fonik_click_to_call_manage'), 'A superadmin must not bypass a disabled tenant service using personal permissions.');
database::$selectedRows = [['permission_name' => 'fonik_popup_manage', 'permission_assigned' => 'true']];
assertSameValue(true, FonikAddonsPage::hasServiceAccess('fonik_popup_manage'), 'A superadmin must receive service access from the tenant admin permission.');
assertSameValue(false, FonikAddonsPage::hasServiceAccess('fonik_click_to_call_manage'), 'A superadmin must be denied services not enabled for the tenant admin.');
database::$selectedRows = [];

$_SERVER['PHP_SELF'] = '/app/fonik_addons/company.php';
ob_start();
FonikAddonsPage::formStart();
$formStart = (string) ob_get_clean();
assertSameValue(
	true,
	str_contains($formStart, 'name="csrf-name"') && str_contains($formStart, 'value="csrf-hash"'),
	'The form must submit the dynamic CSRF token name and hash generated by FusionPBX.'
);

$documentationUrl = new ReflectionMethod(FonikAddonsPage::class, 'documentationUrl');
$_SESSION['domain_name'] = 'codarx.fonik.cloud';
$_SESSION['fonik_addons']['popup_documentation_url']['text'] = '';
assertSameValue(
	'https://codarx.fonik.cloud/docs/Pop-up.pdf',
	$documentationUrl->invoke(null, 'popup_documentation_url'),
	'Popup documentation must default to the active tenant domain.'
);
$_SESSION['fonik_addons']['secure_call_documentation_url']['text'] = 'https://etehad.fonik.cloud/docs/security-call.pdf';
assertSameValue(
	'https://codarx.fonik.cloud/docs/security-call.pdf',
	$documentationUrl->invoke(null, 'secure_call_documentation_url'),
	'The shared documentation host must be replaced with the active tenant domain.'
);
$_SESSION['fonik_addons']['popup_documentation_url']['text'] = 'https://docs.example.com/popup.pdf';
assertSameValue(
	'https://docs.example.com/popup.pdf',
	$documentationUrl->invoke(null, 'popup_documentation_url'),
	'A valid HTTPS documentation URL must be accepted.'
);
$_SESSION['fonik_addons']['popup_documentation_url']['text'] = 'javascript:alert(1)';
assertSameValue('', $documentationUrl->invoke(null, 'popup_documentation_url'), 'Unsafe documentation URL schemes must be rejected.');

require_once dirname(__DIR__).'/resources/classes/fonik_tenant_permissions.php';
database::$selectedRows = [['group_uuid' => '080acfeb-7594-41a3-9e3c-f77e81615d2e']];
database::$executedSql = [];
FonikTenantPermissions::save(
	'22222222-2222-4222-8222-222222222222',
	['fonik_click_to_call_manage' => 'true']
);
assertSameValue(24, count(database::$executedSql), 'Saving tenant permissions must cover all service and recording grants.');
assertSameValue(true, str_contains(database::$executedSql[0], '"permission_assigned":"true"'), 'The selected permission must be persisted as true.');
assertSameValue(false, str_contains(database::$executedSql[0], '"group_name"'), 'The update query must not receive unused PDO parameters.');

$_SESSION['domain_uuid'] = '22222222-2222-4222-8222-222222222222';
database::$selectedRows = [
	['permission_name' => FonikTenantPermissions::CLICK_TO_CALL_RECORD, 'permission_assigned' => 'true'],
	['permission_name' => FonikTenantPermissions::SECURE_CALL_RECORD, 'permission_assigned' => 'false'],
];
assertSameValue(true, FonikAddonsPage::canRecord(FonikTenantPermissions::CLICK_TO_CALL_RECORD), 'An explicit tenant recording grant enables only that service.');
assertSameValue(false, FonikAddonsPage::canRecord(FonikTenantPermissions::SECURE_CALL_RECORD), 'A revoked grant must take effect without refreshing the session.');
assertSameValue(false, FonikAddonsPage::canRecord(FonikTenantPermissions::CAMPAIGN_RECORD), 'A missing grant must default to off.');

database::$selectedRows = [];
database::$executedSql = [];
FonikTenantPermissions::setFeatureEnabled('22222222-2222-4222-8222-222222222222', true);
assertSameValue(true, $_SESSION['fonik_addons']['enabled']['boolean'], 'Saving an active company must enable the tenant in the current session.');
assertSameValue(2, count(database::$executedSql), 'A missing tenant feature setting must be updated or inserted.');
assertSameValue(true, str_contains(database::$executedSql[1], "'fonik_addons', 'enabled'"), 'The inserted tenant setting must target fonik_addons.enabled.');

$companyPageSource = file_get_contents(dirname(__DIR__).'/company.php');
assertSameValue(true, is_string($companyPageSource), 'The Company Settings page source must be readable.');
assertSameValue(false, str_contains((string) $companyPageSource, "checkbox('is_active'"), 'Company Settings must not render a separate active-state field.');
assertSameValue(true, str_contains((string) $companyPageSource, "\$context['company_exists']\n"), 'The company badge must derive its state from API existence.');
assertSameValue(false, str_contains((string) $companyPageSource, 'name="name" maxlength="255" value='), 'An existing company name must not remain editable.');
assertSameValue(true, str_contains((string) $companyPageSource, "FonikAddonsPage::field('شناسه شرکت', '<span"), 'The company ID must be rendered as display-only text.');

$servicePageFiles = ['click_to_call.php', 'popup.php', 'callback.php', 'gateway_sync.php', 'record_notify.php', 'secure_call.php', 'campaigns.php'];
foreach ($servicePageFiles as $servicePageFile) {
	$servicePageSource = file_get_contents(dirname(__DIR__).'/'.$servicePageFile);
	assertSameValue(true, is_string($servicePageSource), $servicePageFile.' source must be readable.');
	$startCall = [];
	assertSameValue(1, preg_match('/FonikAddonsPage::start\(([\s\S]*?)\);/', (string) $servicePageSource, $startCall), $servicePageFile.' must render the shared page header.');
	assertSameValue(
		false,
		str_contains((string) ($startCall[1] ?? ''), 'FILTER_VALIDATE_BOOLEAN'),
		$servicePageFile.' must not pass a service status badge to the page header.'
	);
}

require_once dirname(__DIR__, 3).'/resources/classes/menu.php';
$menu = new menu();
$visibility = new ReflectionMethod($menu, 'runtime_item_visible');
$tooltip = new ReflectionMethod($menu, 'runtime_item_tooltip');
$fonikParent = ['uuid' => '929a8d95-1ddb-4400-9a12-6d94b461ec66'];
$companyMenuItem = ['uuid' => 'b0af7bb9-c86a-4252-9ce0-ecd8488d895b'];
$clickMenuItem = ['uuid' => 'db0eefde-f64b-408f-ae9f-789fc24fca1a'];
$popupMenuItem = ['uuid' => '94b4cce1-a6c4-4918-a631-0252bfb18957'];
$callbackMenuItem = ['uuid' => '44903cd9-a1e4-45ab-a004-f24b8bdd9061'];

$_SESSION['groups'] = [['group_name' => 'admin']];
$_SESSION['permissions'] = ['fonik_click_to_call_manage' => true];
$_SESSION['fonik_addons']['enabled']['boolean'] = false;
assertSameValue(true, $visibility->invoke($menu, $fonikParent), 'A tenant without Fonik access must still see the parent menu.');
assertSameValue(true, $visibility->invoke($menu, $clickMenuItem), 'A tenant without Fonik access must still see service menu items.');

$_SESSION['fonik_addons']['enabled']['boolean'] = true;
assertSameValue(true, $visibility->invoke($menu, $fonikParent), 'A tenant with a module permission must see the parent menu.');
assertSameValue(true, $visibility->invoke($menu, $clickMenuItem), 'An enabled tenant must see a permitted module.');
assertSameValue(true, $visibility->invoke($menu, $popupMenuItem), 'An enabled tenant must see a module even without its permission.');
assertSameValue(true, $visibility->invoke($menu, $callbackMenuItem), 'An enabled tenant must see Callback before access is granted.');
assertSameValue(false, $visibility->invoke($menu, $companyMenuItem), 'An admin must not see company settings.');

$_SESSION['permissions']['fonik_callback_missed'] = true;
assertSameValue(true, $visibility->invoke($menu, $callbackMenuItem), 'Any Callback sub-permission must show the Callback menu.');

$_SESSION['permissions'] = [];
assertSameValue(true, $visibility->invoke($menu, $fonikParent), 'An enabled tenant without module permissions must see the parent menu.');
assertSameValue(true, $visibility->invoke($menu, $clickMenuItem), 'An enabled tenant without module permissions must see service menu items.');

$_SESSION['groups'] = [['group_name' => 'superadmin']];
$_SESSION['permissions'] = [];
assertSameValue(true, $visibility->invoke($menu, $fonikParent), 'An enabled tenant must show the parent menu to an authorized superadmin.');
assertSameValue(true, $visibility->invoke($menu, $companyMenuItem), 'A superadmin must see company settings without a cached permission entry.');
assertSameValue('Company Settings', $tooltip->invoke($menu, $companyMenuItem), 'Company settings must have an English hover title.');
assertSameValue('Callback', $tooltip->invoke($menu, $callbackMenuItem), 'Callback must have an English hover title.');

echo "All Fonik add-ons validation tests passed.\n";
