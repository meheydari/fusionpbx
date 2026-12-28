<?php

declare(strict_types=1);

final class FonikCampaign
{
	public const TIMEZONE = 'Asia/Tehran';

	/** @return array{gateways: array, queues: array} */
	public static function tenantDestinations(string $domainUuid): array
	{
		$db = new database();
		$params = ['domain_uuid' => $domainUuid];
		$gatewayRows = $db->select(
			"select gateway, username from v_gateways where domain_uuid = :domain_uuid and enabled = 'true' order by gateway",
			$params
		);
		$queueRows = $db->select(
			'select q.queue_extension, q.queue_name, count(distinct a.call_center_agent_uuid) as operators
			from v_call_center_queues q
			left join v_call_center_tiers t on t.call_center_queue_uuid = q.call_center_queue_uuid and t.domain_uuid = q.domain_uuid
			left join v_call_center_agents a on a.call_center_agent_uuid = t.call_center_agent_uuid and a.domain_uuid = q.domain_uuid
			where q.domain_uuid = :domain_uuid
			group by q.call_center_queue_uuid, q.queue_extension, q.queue_name order by q.queue_name',
			$params
		);
		$gateways = [];
		$queues = [];
		foreach (is_array($gatewayRows) ? $gatewayRows : [] as $row) {
			$number = self::digits(trim((string) $row['username']));
			if (preg_match('/^\+?[0-9]+$/D', $number)) {
				$gateways[$number] = (string) $row['gateway'];
			}
		}
		foreach (is_array($queueRows) ? $queueRows : [] as $row) {
			$number = (string) $row['queue_extension'];
			if (preg_match('/^[0-9]+$/D', $number)) {
				$queues[$number] = ['name' => (string) $row['queue_name'], 'operators' => (int) $row['operators']];
			}
		}
		return ['gateways' => $gateways, 'queues' => $queues];
	}

	public static function validatePlan(array $form, array $validated, array $destinations): array
	{
		$payload = $validated['payload'];
		$errors = [];
		$queue = $destinations['queues'][$payload['queue_number']] ?? null;
		$operators = $queue['operators'] ?? 0;
		if (!isset($destinations['gateways'][$payload['gateway']]) || $queue === null) {
			$errors[] = 'ترانک نکسفون و صف را از فهرست همین دامنه انتخاب کنید.';
		}
		elseif ($operators === 0) {
			$errors[] = 'صف انتخاب‌شده اپراتور ندارد.';
		}
		$positive = ['options' => ['min_range' => 1]];
		$concurrency = filter_var(self::digits((string) ($form['concurrency'] ?? '')), FILTER_VALIDATE_INT, $positive);
		$maxDuration = filter_var(self::digits((string) ($form['max_duration'] ?? '')), FILTER_VALIDATE_INT, $positive);
		$responders = filter_var(self::digits((string) ($form['responding_operators'] ?? '')), FILTER_VALIDATE_INT, $positive);
		if ($operators > 0 && ($responders === false || $responders > $operators)) {
			$errors[] = 'تعداد اپراتورهای پاسخگو باید بین ۱ و '.$operators.' باشد.';
		}
		if ($concurrency === false || $maxDuration === false) {
			$errors[] = 'تعداد تماس همزمان و حداکثر طول مکالمه باید بزرگ‌تر از صفر باشند.';
		}
		$start = new DateTimeImmutable($payload['start_datetime']);
		$endTime = self::digits((string) ($form['end_time'] ?? ''));
		if (!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $endTime) || $endTime.':00' <= $start->format('H:i:s')) {
			$errors[] = 'ساعت پایان باید بعد از ساعت شروع و در همان روز باشد.';
		}
		if ($errors !== []) {
			return ['errors' => $errors, 'capacity' => 0];
		}
		[$hour, $minute] = array_map('intval', explode(':', $endTime));
		$end = $start->setTime($hour, $minute);
		$window = $end->getTimestamp() - $start->getTimestamp();
		$interval = $payload['interval'];
		$batchSize = min($responders, $concurrency);
		$capacity = intdiv($window, $interval) * $batchSize;
		$count = count($payload['numbers']);
		if ($count > $capacity) {
			$errors[] = 'حداکثر تعداد شماره‌های مجاز '.$capacity.' است.';
		}
		// Fonik dispatches one number per interval. Budget for calls at their estimated maximum length.
		$lastOffset = ($count - 1) * $interval;
		if ($maxDuration > $window - $lastOffset) {
			$errors[] = 'آخرین مکالمه در بازه پاسخگویی جا نمی‌گیرد.';
		}
		if (min($count, intdiv($maxDuration - 1, $interval) + 1) > $batchSize) {
			$errors[] = 'با این فاصله و طول مکالمه، تعداد تماس همزمان از ظرفیت صف بیشتر می‌شود.';
		}
		return ['errors' => $errors, 'capacity' => $capacity];
	}

	public static function validate(array $input, bool $canRecord): array
	{
		$input = array_map(static fn ($value): string => is_string($value) ? trim($value) : '', $input);
		$numbers = preg_split('/[\s,،.]+/u', self::digits($input['numbers'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
		$start = self::digits($input['start_datetime'] ?? '');
		if (strlen($start) === 16) {
			$start .= ':00';
		}
		$date = preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $start)
			? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $start, new DateTimeZone(self::TIMEZONE))
			: false;
		$interval = filter_var(self::digits($input['interval'] ?? ''), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		$gateway = self::digits($input['gateway'] ?? '');
		$queue = self::digits($input['queue_number'] ?? '');
		$name = $input['name'] ?? '';
		$record = ($input['record_call'] ?? '') === 'true';
		$errors = [];

		if ($name === '') {
			$errors[] = 'نام کمپین را وارد کنید.';
		}
		if ($numbers === [] || preg_grep('/^09[0-9]{9}$/D', $numbers, PREG_GREP_INVERT)) {
			$errors[] = 'هر شماره مقصد باید ۱۱ رقمی باشد و با ۰۹ شروع شود.';
		}
		elseif (count($numbers) !== count(array_unique($numbers))) {
			$errors[] = 'شماره‌های مقصد نباید تکراری باشند.';
		}
		if (!$date || $date->format('Y-m-d\TH:i:s') !== $start) {
			$errors[] = 'تاریخ و ساعت شروع معتبر نیست.';
		}
		if ($interval === false) {
			$errors[] = 'فاصله تماس‌ها باید یک عدد صحیح بزرگ‌تر از صفر باشد.';
		}
		if (!preg_match('/^\+?[0-9]+$/D', $gateway) || !preg_match('/^[0-9]+$/D', $queue)) {
			$errors[] = 'شماره ترانک نکسفون و شماره صف را بررسی کنید.';
		}
		if ($record && !$canRecord) {
			$errors[] = 'ضبط تماس برای این شرکت مجاز نیست.';
		}
		if ($errors !== []) {
			return ['errors' => $errors, 'payload' => [], 'last' => ''];
		}
		$gaps = count($numbers) - 1;
		$limit = new DateTimeImmutable('9999-12-31 23:59:59', new DateTimeZone(self::TIMEZONE));
		if ($gaps > 0 && $interval > intdiv($limit->getTimestamp() - $date->getTimestamp(), $gaps)) {
			return ['errors' => ['زمان تقریبی آخرین تماس خارج از محدوده است.'], 'payload' => [], 'last' => ''];
		}

		return [
			'errors' => [],
			'payload' => [
				'name' => $name, 'numbers' => $numbers, 'start_datetime' => $date->format(DATE_ATOM),
				'interval' => $interval, 'gateway' => $gateway, 'queue_number' => $queue, 'record_call' => $record,
			],
			'last' => $date->setTimestamp($date->getTimestamp() + $gaps * $interval)->format('Y/m/d H:i:s'),
		];
	}

	public static function digits(string $value): string
	{
		return strtr($value, array_combine(
			preg_split('//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY),
			str_split('01234567890123456789')
		));
	}

	public static function status(string $status): string
	{
		return match ($status) {
			'scheduled' => 'زمان‌بندی‌شده',
			'running' => 'در حال اجرا',
			'completed' => 'پایان‌یافته',
			'cancelled' => 'لغوشده',
			'failed' => 'ناموفق',
			default => 'نامشخص',
		};
	}

	public static function error(string $code): string
	{
		return match ($code) {
			'gateway_not_registered' => 'ترانک نکسفون در زمان شروع رجیستر نبود.',
			'queue_not_found' => 'صف تماس پیدا نشد.',
			'queue_has_no_agents' => 'صف تماس اپراتور ندارد.',
			'service_not_active' => 'سرویس کمپین فعال نیست.',
			'recording_not_allowed' => 'ضبط تماس مجاز نیست.',
			'runner_start_failed' => 'اجرای کمپین آغاز نشد.',
			'only_scheduled_campaign_can_be_updated' => 'فقط کمپین زمان‌بندی‌شده قابل ویرایش است.',
			default => 'عملیات کمپین انجام نشد.',
		};
	}

	public static function date(string $value, string $format = 'Y/m/d H:i'): string
	{
		if ($value !== '') {
			try {
				$zone = new DateTimeZone(self::TIMEZONE);
				return (new DateTimeImmutable($value, $zone))->setTimezone($zone)->format($format);
			}
			catch (Exception) {
				// An invalid API date has no display value.
			}
		}
		return '';
	}
}
