<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2).'/resources/require.php';
require_once 'resources/check_auth.php';
require_once __DIR__.'/resources/classes/fonik_api_client.php';
require_once __DIR__.'/resources/classes/fonik_addons_page.php';
require_once __DIR__.'/resources/classes/fonik_campaign.php';

FonikAddonsPage::requireAccess('fonik_campaign_manage');
$context = FonikAddonsPage::context();
$api = $context['api'];
$companyId = (int) ($context['company']['id'] ?? 0);
$companyKey = (string) ($context['company']['api_key'] ?? '');
$scope = $context['domain'].':'.$companyId;
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
$mode = $_GET['view'] ?? '';
$url = 'campaigns.php'.($id === null ? '' : '?id='.$id);
$error = $context['error'];
$campaign = $campaigns = $preview = $errors = [];
$canRecord = false;

if ($context['company_exists'] && $error === '') {
	$service = FonikAddonsPage::loadService($api, $companyId, 'campaign-call-service');
	$canRecord = ($service['data']['has_record'] ?? false) === true
		&& FonikAddonsPage::canRecord(FonikTenantPermissions::CAMPAIGN_RECORD);
	if ($service['error'] !== '') {
		$error = 'دریافت وضعیت سرویس کمپین انجام نشد.';
	}
	elseif (($service['data']['enabled'] ?? false) !== true) {
		$error = 'سرویس کمپین فعال نیست.';
	}
	elseif ($id !== null || !in_array($mode, ['new', 'preview'], true)) {
		$result = $api->campaigns($companyId, $companyKey, $id);
		if (!$result['ok']) {
			$error = $result['status'] === 404 && $id !== null ? 'کمپین پیدا نشد.' : 'دریافت اطلاعات کمپین انجام نشد.';
		}
		elseif ($id !== null) {
			$campaign = $result['data'];
		}
		else {
			$campaigns = $result['data'];
		}
	}
}

$unsuccessfulNumbers = FonikCampaign::reportNumbers($campaign['unsuccessful_number'] ?? null);
if ($mode === 'download-unsuccessful' && $_SERVER['REQUEST_METHOD'] === 'GET') {
	if ($id === null || !$context['company_exists'] || $error !== '') {
		http_response_code(404);
		exit;
	}
	if ($unsuccessfulNumbers === []) {
		http_response_code(204);
		exit;
	}
	header('Content-Type: text/plain; charset=utf-8');
	header('Content-Disposition: attachment; filename="campaign-'.$id.'-unsuccessful.txt"');
	header('Cache-Control: no-store');
	echo implode("\r\n", $unsuccessfulNumbers)."\r\n";
	exit;
}

$status = (string) ($campaign['status'] ?? '');
$statusBadge = static function (string $status): string {
	$tone = match ($status) {
		'scheduled' => 'scheduled',
		'running' => 'running',
		'completed' => 'completed',
		'failed' => 'failed',
		default => 'neutral',
	};
	return '<span class="fonik-status campaign-status campaign-status--'.$tone.'">'
		.escape(FonikCampaign::status($status)).'</span>';
};
$campaignDate = static function (string $value, bool $seconds = false): string {
	$iso = FonikCampaign::date($value, DATE_ATOM);
	if ($iso === '') {
		return '';
	}
	return '<time dir="ltr" datetime="'.escape($iso).'" data-campaign-date'
		.($seconds ? ' data-seconds' : '').'>'
		.escape(FonikCampaign::date($iso, $seconds ? 'Y/m/d H:i:s' : 'Y/m/d H:i')).'</time>';
};
$editable = $id === null || $status === 'scheduled';
$cancellable = $id !== null && in_array($status, ['scheduled', 'running'], true);
$form = [
	'name' => $campaign['name'] ?? '',
	'numbers' => implode("\n", (array) ($campaign['numbers'] ?? [])),
	'start_datetime' => FonikCampaign::date((string) ($campaign['start_datetime'] ?? ''), 'Y-m-d\TH:i:s'),
	'interval' => $campaign['interval'] ?? '',
	'gateway' => $campaign['gateway_number'] ?? '',
	'queue_number' => $campaign['queue_number'] ?? '',
	'record_call' => $campaign['record_call'] ?? false,
];
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$action = $post ? ($_POST['action'] ?? '') : '';
if ($action === 'import_numbers') {
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');
	if (!$context['company_exists'] || $error !== '' || !$editable || ($_POST['scope'] ?? '') !== $scope) {
		http_response_code(403);
		echo json_encode(['error' => 'ورود شماره برای این کمپین مجاز نیست.']);
		exit;
	}
	FonikAddonsPage::validatePostToken();
	require_once __DIR__.'/resources/classes/fonik_campaign_import.php';
	try {
		$file = $_FILES['numbers_file'] ?? [];
		echo json_encode(FonikCampaignImport::read($file));
	}
	catch (RuntimeException $exception) {
		http_response_code(422);
		echo json_encode(['error' => $exception->getMessage()]);
	}
	exit;
}
$form['concurrency'] = $campaign['concurrency'] ?? '';
$form['responding_operators'] = '';
$form['end_time'] = FonikCampaign::date((string) ($campaign['end_datetime'] ?? ''), 'H:i');
$form['max_duration'] = '';
$destinations = ['gateways' => [], 'queues' => []];
if ($context['company_exists'] && $error === '' && $editable
	&& (in_array($mode, ['new', 'edit'], true) || in_array($action, ['preview', 'save'], true))) {
	$destinations = FonikCampaign::tenantDestinations((string) $_SESSION['domain_uuid']);
}
if ($post && $context['company_exists'] && $error === '') {
	FonikAddonsPage::validatePostToken();
	if (($_POST['scope'] ?? '') !== $scope) {
		$errors[] = 'دامنه فعال تغییر کرده است. صفحه را دوباره باز کنید.';
	}
	elseif ($action === 'cancel' && $cancellable) {
		$result = $api->cancelCampaign($companyId, $companyKey, $id);
		if ($result['ok']) {
			message::add('کمپین لغو شد.');
			FonikAddonsPage::redirect($url);
		}
		$errors[] = FonikCampaign::error($result['error']);
	}
	elseif ($action === 'preview' && $editable) {
		foreach ($form as $field => $value) {
			$form[$field] = is_string($_POST[$field] ?? null) ? $_POST[$field] : '';
		}
		$validated = FonikCampaign::validate($form, $canRecord);
		$errors = $validated['errors'];
		if ($errors === []) {
			$plan = FonikCampaign::validatePlan($form, $validated, $destinations);
			$errors = $plan['errors'];
		}
		if ($errors === []) {
			$nonce = bin2hex(random_bytes(24));
			$_SESSION['fonik_campaign_preview'] = [
				'nonce' => $nonce, 'scope' => $scope, 'id' => $id,
				'expires' => time() + 900,
				'updated_at' => $campaign['updated_at'] ?? null,
				'form' => $form,
				'summary' => $plan + ['nonce' => $nonce],
			];
			FonikAddonsPage::redirect($url.($id === null ? '?' : '&').'view=preview');
		}
	}
	elseif ($action === 'save' && $editable) {
		$pending = $_SESSION['fonik_campaign_preview'] ?? [];
		$nonce = $_POST['preview'] ?? '';
		if (is_string($nonce) && isset($pending['nonce']) && hash_equals($pending['nonce'], $nonce)
			&& $pending['scope'] === $scope && $pending['id'] === $id && $pending['expires'] >= time()
			&& $pending['updated_at'] === ($campaign['updated_at'] ?? null)
			&& isset($pending['form'])) {
			unset($_SESSION['fonik_campaign_preview']);
			$form = $pending['form'];
			$validated = FonikCampaign::validate($form, $canRecord);
			$errors = $validated['errors'];
			if ($errors === []) {
				$plan = FonikCampaign::validatePlan($form, $validated, $destinations);
				$errors = $plan['errors'];
			}
			if ($errors === []) {
				$payload = $plan['payload'];
				if ($id !== null && $payload['gateway'] === ($campaign['gateway_number'] ?? null)) {
					unset($payload['gateway']);
				}
				$result = $api->saveCampaign($companyId, $companyKey, $payload, $id);
				if ($result['ok']) {
					message::add('کمپین ذخیره شد.');
					$savedId = (int) ($result['data']['id'] ?? $id);
					FonikAddonsPage::redirect('campaigns.php'.($savedId > 0 ? '?id='.$savedId : ''));
				}
				$errors[] = FonikCampaign::error($result['error']);
			}
		}
		else {
			$errors[] = 'پیش‌نمایش منقضی شده است. دوباره زمان‌بندی را بررسی کنید.';
		}
	}
	elseif ($action !== 'cancel') {
		$errors[] = 'این عملیات در وضعیت فعلی کمپین مجاز نیست.';
	}
	else {
		$errors[] = 'این کمپین دیگر قابل لغو نیست.';
	}
}

if (!$post && $mode === 'preview' && $editable && $error === '' && $context['company_exists']) {
	$pending = $_SESSION['fonik_campaign_preview'] ?? [];
	if (isset($pending['summary']['payload']['concurrency']) && $pending['scope'] === $scope && $pending['id'] === $id
		&& $pending['expires'] >= time() && $pending['updated_at'] === ($campaign['updated_at'] ?? null)) {
		$preview = $pending['summary'];
	}
	else {
		message::add('پیش‌نمایش منقضی شده است. دوباره زمان‌بندی را بررسی کنید.', 'negative');
		FonikAddonsPage::redirect($url.($id === null ? '?view=new' : '&view=edit'));
	}
}

$showForm = $editable && ($mode === 'new' || $mode === 'edit' || $preview !== [] || ($post && in_array($_POST['action'] ?? '', ['preview', 'save'], true)));
$title = $showForm ? ($id === null ? 'کمپین جدید' : 'ویرایش کمپین') : 'کمپین تماس';
$actions = [];
if ($id !== null || $showForm) {
	$actions[] = ['label' => 'بازگشت', 'id' => 'btn_back', 'link' => $showForm && $id !== null ? $url : 'campaigns.php'];
}
if ($error === '' && $context['company_exists']) {
	if ($showForm) {
		$actions[] = [
			'type' => 'submit',
			'id' => 'btn_save',
			'form' => 'fonik-campaign-form',
			'label' => $preview === [] ? 'بررسی زمان‌بندی' : 'تأیید و ذخیره',
		];
	}
	elseif ($id === null) {
		$actions[] = ['label' => 'افزودن', 'id' => 'btn_add', 'link' => 'campaigns.php?view=new'];
	}
	elseif ($mode !== 'cancel' && $unsuccessfulNumbers !== []) {
		$actions[] = [
			'label' => 'دانلود شماره‌های ناموفق',
			'icon' => 'download',
			'link' => $url.'&view=download-unsuccessful',
		];
	}
}
$document['title'] = $title;
require_once 'resources/header.php';
FonikAddonsPage::start($title, '', 'campaign_documentation_url', actions: $actions);
FonikAddonsPage::panelStart();
?>
<?php if ($error !== ''): ?>
	<?php FonikAddonsPage::notice($error, 'error'); ?>
<?php elseif (!$context['company_exists']): ?>
	<?php FonikAddonsPage::companyMissing(); ?>
<?php else: ?>
	<?php if ($errors !== []) { FonikAddonsPage::notice(implode(' ', $errors), 'error'); } ?>
	<?php if ($preview !== []): ?>
		<?php FonikAddonsPage::formStart('fonik-campaign-form'); ?>
		<input type="hidden" name="action" value="save">
		<input type="hidden" name="scope" value="<?= escape($scope) ?>">
		<input type="hidden" name="preview" value="<?= escape($preview['nonce']) ?>">
		<?php FonikAddonsPage::fieldsStart(); ?>
		<?php FonikAddonsPage::field('تعداد شماره‌ها', (string) count($preview['payload']['numbers'])); ?>
		<?php FonikAddonsPage::field('حداکثر تعداد شماره‌های مجاز', (string) $preview['capacity']); ?>
		<?php FonikAddonsPage::field('آخرین ارسال تقریبی', $campaignDate($preview['last'], true)); ?>
		<?php FonikAddonsPage::fieldsEnd(); ?>
		</form>
	<?php elseif ($showForm): ?>
		<?php FonikAddonsPage::formStart('fonik-campaign-form'); ?>
		<input type="hidden" name="action" value="preview">
		<input type="hidden" name="scope" value="<?= escape($scope) ?>">
		<?php
		FonikAddonsPage::fieldsStart();
		FonikAddonsPage::field('نام کمپین', '<input type="text" class="formfld" required name="name" aria-label="نام کمپین" dir="auto" value="'.escape((string) $form['name']).'">');
		foreach (['gateway' => ['ترانک نکسفون', 'gateways'], 'queue_number' => ['صف تماس', 'queues']] as $name => [$label, $key]) {
			$element = '<select class="formfld" required name="'.$name.'" aria-label="'.$label.'"><option value="">انتخاب کنید</option>';
			foreach ($destinations[$key] as $number => $option) {
				$number = (string) $number;
				$labelText = is_array($option) ? $option['name'] : $option;
				$operators = is_array($option) ? ' data-operators="'.$option['operators'].'"' : '';
				$selected = $number === (string) $form[$name] ? ' selected' : '';
				$element .= '<option value="'.escape($number).'"'.$selected.$operators.'>'.escape($labelText.' ('.$number.')').'</option>';
			}
			FonikAddonsPage::field($label, $element.'</select>');
		}
		FonikAddonsPage::field('تعداد اپراتورهای صف', '<output id="campaign-operators">—</output>');
		foreach ([
			'numbers' => ['شماره‌های مقصد', 'textarea', 'ltr'],
			'start_datetime' => ['زمان شروع (تهران)', 'datetime-local', 'ltr'],
			'end_time' => ['ساعت پایان کار (تهران)', 'time', 'ltr'],
			'interval' => ['فاصله بین دسته‌های تماس (ثانیه)', 'number', 'ltr'],
			'concurrency' => ['تعداد تماس همزمان', 'number', 'ltr'],
			'responding_operators' => ['تعداد اپراتور پاسخگو', 'number', 'ltr'],
			'max_duration' => ['حداکثر طول مکالمه هر اپراتور (ثانیه)', 'number', 'ltr'],
		] as $name => [$label, $type, $direction]) {
			$value = escape((string) $form[$name]);
			$attributes = ' class="formfld" required name="'.$name.'" aria-label="'.$label.'" dir="'.$direction.'"';
			if ($name === 'responding_operators') {
				$attributes .= ' aria-describedby="campaign-responders-error"';
			}
			$element = $type === 'textarea'
				? '<div class="campaign-number-editor">'
					.'<ul class="campaign-number-tags" aria-label="شماره‌های افزوده‌شده" hidden></ul>'
					.'<textarea'.$attributes.' rows="5" inputmode="tel" spellcheck="false">'.$value.'</textarea>'
					.'<div class="campaign-number-toolbar" hidden>'
					.'<span>جداکننده: اینتر، فاصله، ویرگول یا نقطه</span>'
					.'<button type="button" class="btn btn-default" data-import-numbers>ورود فایل TXT</button>'
					.'<input type="file" accept=".txt" data-numbers-file hidden>'
					.'<button type="button" class="btn btn-default" data-add-numbers>افزودن شماره‌ها</button></div>'
					.'<p class="campaign-number-error" role="status" hidden></p></div>'
				: '<input'.$attributes.' type="'.$type.'" value="'.$value.'"'.match ($type) {
					'number' => ' min="1" step="1"',
					'datetime-local' => ' step="1"',
					default => '',
				}.'>';
			if ($name === 'responding_operators') {
				$element .= '<p id="campaign-responders-error" class="campaign-field-error" role="status" hidden></p>';
			}
			FonikAddonsPage::field($label, $element);
		}
		FonikAddonsPage::field('حداکثر تعداد شماره‌های مجاز', '<output id="campaign-capacity">—</output>');
		if ($canRecord) {
			FonikAddonsPage::field('ضبط تماس', FonikAddonsPage::checkbox('record_call', $form['record_call']));
		}
		FonikAddonsPage::fieldsEnd();
		?>
		</form>
		<script src="<?= escape(PROJECT_PATH) ?>/app/fonik_addons/resources/js/campaign-plan.js" defer></script>
	<?php elseif ($id !== null): ?>
		<?php if ($editable): ?>
			<?= button::create(['type' => 'button', 'label' => 'ویرایش', 'icon' => 'edit', 'link' => $url.'&view=edit']) ?>
		<?php endif; ?>
		<?php if ($cancellable && $mode !== 'cancel'): ?>
			<?= button::create(['type' => 'button', 'label' => 'لغو کمپین', 'icon' => 'times', 'link' => $url.'&view=cancel']) ?>
		<?php endif; ?>
		<?php
		$numbers = (array) ($campaign['numbers'] ?? []);
		FonikAddonsPage::fieldsStart();
		foreach ([
			'نام کمپین' => $form['name'],
			'وضعیت' => FonikCampaign::status($status),
			'شماره‌های برداشته‌شده' => (int) ($campaign['current_index'] ?? 0).' / '.count($numbers),
			'فاصله تماس‌ها (ثانیه)' => $form['interval'],
			'ترانک نکسفون' => $form['gateway'],
			'شماره صف' => $form['queue_number'],
			'ضبط تماس' => $canRecord ? ($form['record_call'] ? 'فعال' : 'غیرفعال') : '',
		] as $label => $value) {
			if ($value !== '') {
				FonikAddonsPage::field($label, $label === 'وضعیت' ? $statusBadge($status) : '<bdi>'.escape((string) $value).'</bdi>');
			}
		}
		foreach ([
			'start_datetime' => 'زمان برنامه‌ریزی‌شده (تهران)',
			'started_at' => 'شروع اجرا',
			'completed_at' => 'پایان اجرا',
			'cancelled_at' => 'زمان لغو',
		] as $key => $label) {
			$date = $campaignDate((string) ($campaign[$key] ?? ''));
			if ($date !== '') {
				FonikAddonsPage::field($label, $date);
			}
		}
		$numberList = '—';
		if ($numbers !== []) {
			$numberList = '<ul class="campaign-number-tags campaign-number-tags--readonly" aria-label="شماره‌های مقصد">';
			foreach ($numbers as $number) {
				$numberList .= '<li><bdi dir="ltr">'.escape((string) $number).'</bdi></li>';
			}
			$numberList .= '</ul>';
		}
		FonikAddonsPage::field('شماره‌های مقصد', $numberList);
		FonikAddonsPage::fieldsEnd();
		if (!empty($campaign['execution_error'])) {
			FonikAddonsPage::notice(FonikCampaign::error((string) $campaign['execution_error']), 'error');
		}
		?>
		<?php if ($mode === 'cancel' && $cancellable): ?>
			<?php FonikAddonsPage::formStart(); ?>
			<input type="hidden" name="action" value="cancel">
			<input type="hidden" name="scope" value="<?= escape($scope) ?>">
			<?php FonikAddonsPage::submit('تأیید لغو کمپین'); ?>
			</form>
		<?php elseif (!$post && $errors === [] && $cancellable): ?>
			<script src="<?= escape(PROJECT_PATH) ?>/app/fonik_addons/resources/js/campaign-refresh.js" defer></script>
		<?php endif; ?>
	<?php else: ?>
		<?php if ($campaigns === []): ?>
			<?php FonikAddonsPage::notice('کمپینی ثبت نشده است.', 'info'); ?>
		<?php else: ?>
			<div class="table-responsive">
				<table width="100%" class="list">
					<thead><tr class="list-header">
						<th scope="col">نام کمپین</th><th scope="col">زمان شروع (تهران)</th>
						<th scope="col">وضعیت</th><th scope="col">شماره‌های برداشته‌شده</th>
					</tr></thead>
					<tbody>
					<?php foreach ($campaigns as $row): ?>
						<?php if (!is_array($row) || (int) ($row['id'] ?? 0) <= 0) { continue; } ?>
						<tr class="list-row">
							<td><a href="campaigns.php?id=<?= (int) $row['id'] ?>"><?= escape((string) ($row['name'] ?? '')) ?></a></td>
							<td><?= $campaignDate((string) ($row['start_datetime'] ?? '')) ?></td>
							<td><?= $statusBadge((string) ($row['status'] ?? '')) ?></td>
							<td><bdi><?= (int) ($row['current_index'] ?? 0) ?> / <?= count((array) ($row['numbers'] ?? [])) ?></bdi></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
	<?php endif; ?>
<?php endif; ?>
<script src="<?= escape(PROJECT_PATH) ?>/app/fonik_addons/resources/js/campaign-dates.js" defer></script>
<?php
FonikAddonsPage::panelEnd();
FonikAddonsPage::end();
require_once 'resources/footer.php';
