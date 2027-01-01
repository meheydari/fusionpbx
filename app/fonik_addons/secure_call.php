<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2).'/resources/require.php';
require_once 'resources/check_auth.php';
require_once __DIR__.'/resources/classes/fonik_api_client.php';
require_once __DIR__.'/resources/classes/fonik_addons_validator.php';
require_once __DIR__.'/resources/classes/fonik_addons_page.php';

FonikAddonsPage::requireAccess('fonik_secure_call_manage');
$canRecord = FonikAddonsPage::canRecord(FonikTenantPermissions::SECURE_CALL_RECORD);
$context = FonikAddonsPage::context();
$service = ['exists' => false, 'data' => [], 'error' => ''];
$ttlOptions = ['options' => [], 'error' => ''];

if ($context['company_exists'] && $context['error'] === '') {
	$service = FonikAddonsPage::loadService($context['api'], (int) $context['company']['id'], 'private-call-service');
	if ($service['error'] === '') {
		$ttlOptions = $context['api']->getPrivateCallTtlOptions();
	}
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ttlOptions['options'] !== []) {
	FonikAddonsPage::validatePostToken();
	$validation = FonikAddonsValidator::secureCall($_POST, $ttlOptions['options']);
	if ($validation['errors'] !== []) {
		message::add(implode(' ', $validation['errors']), 'negative');
	}
	else {
		$validation['payload']['has_record'] = $canRecord && $validation['payload']['has_record'];
		$result = FonikAddonsPage::saveService($context['api'], (int) $context['company']['id'], 'private-call-service', $validation['payload']);
		FonikAddonsPage::completeSave($result, 'secure_call.php');
	}
}

$data = $service['data'];
$ttl = $service['exists'] ? ($data['callback_ttl_minutes'] ?? null) : FonikAddonsValidator::DEFAULT_CALLBACK_TTL_MINUTES;
$document['title'] = 'تماس امن';
require_once 'resources/header.php';
FonikAddonsPage::start(
	'تماس امن',
	'',
	'secure_call_documentation_url',
	null,
	(string) ($context['company']['api_key'] ?? '')
);
FonikAddonsPage::panelStart();

if ($context['error'] !== '') {
	FonikAddonsPage::notice($context['error'], 'error');
}
elseif (!$context['company_exists']) {
	FonikAddonsPage::companyMissing();
}
elseif ($service['error'] !== '') {
	FonikAddonsPage::notice($service['error'], 'error');
}
elseif ($ttlOptions['error'] !== '') {
	FonikAddonsPage::notice($ttlOptions['error'], 'error');
}
else {
	FonikAddonsPage::formStart();
	FonikAddonsPage::fieldsStart();
	FonikAddonsPage::field('وضعیت سرویس', FonikAddonsPage::checkbox('enabled', $data['enabled'] ?? false));
	if ($canRecord) {
		FonikAddonsPage::field('ضبط تماس', FonikAddonsPage::checkbox('has_record', $data['has_record'] ?? false));
	}
	FonikAddonsPage::field(
		'مدت اعتبار تماس بازگشتی',
		FonikAddonsPage::callbackTtlSelect(
			$ttlOptions['options'],
			$ttl,
			FonikAddonsValidator::CALLBACK_TTL_OPTIONS
		)
	);
	FonikAddonsPage::fieldsEnd();
	FonikAddonsPage::submit();
	echo '</form>';
}

FonikAddonsPage::panelEnd();
FonikAddonsPage::end();
require_once 'resources/footer.php';
