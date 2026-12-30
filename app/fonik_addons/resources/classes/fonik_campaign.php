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
		$window = $hour * 3600 + $minute * 60
			- ((int) $start->format('H') * 3600 + (int) $start->format('i') * 60 + (int) $start->format('s'));
		$interval = $payload['interval'];
		$batchSize = min($operators, $concurrency);
		$batchCount = $interval > $window - $maxDuration ? 0 : intdiv($window, $interval + $maxDuration);
		$capacity = $batchCount * $batchSize;
		$count = count($payload['numbers']);
		if ($count > $capacity) {
			$errors[] = 'حداکثر تعداد شماره‌های مجاز '.$capacity.' است.';
			return ['errors' => $errors, 'capacity' => $capacity];
		}
		$payload['concurrency'] = $concurrency;
		$payload['end_datetime'] = $end->format(DATE_ATOM);
		// The API starts a batch every interval. Maximum duration is used for capacity planning.
		$lastOffset = intdiv($count - 1, $concurrency) * $interval;
		return [
			'errors' => [], 'capacity' => $capacity, 'payload' => $payload,
			'last' => $start->setTimestamp($start->getTimestamp() + $lastOffset)->format(DATE_ATOM),
		];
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
			return ['errors' => $errors, 'payload' => []];
		}

		return [
			'errors' => [],
			'payload' => [
				'name' => $name, 'numbers' => $numbers, 'start_datetime' => $date->format(DATE_ATOM),
				'interval' => $interval, 'gateway' => $gateway, 'queue_number' => $queue, 'record_call' => $record,
			],
		];
	}

	public static function reportNumbers(mixed $value): array
	{
		$numbers = [];
		foreach (is_array($value) ? $value : [] as $entry) {
			if (is_string($entry)) {
				$number = self::digits(trim($entry));
				if (preg_match('/^\+?[0-9]+$/D', $number)) {
					$numbers[$number] = $number;
				}
			}
		}
		return array_values($numbers);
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
