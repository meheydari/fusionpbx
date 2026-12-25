<?php

declare(strict_types=1);

final class FonikCampaign
{
	public const TIMEZONE = 'Asia/Tehran';

	public static function validate(array $input, bool $canRecord): array
	{
		$input = array_map(static fn ($value): string => is_string($value) ? trim($value) : '', $input);
		$numbers = preg_split('/[\s,،]+/u', self::digits($input['numbers'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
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
		if ($numbers === [] || preg_grep('/^\+?[0-9]+$/D', $numbers, PREG_GREP_INVERT)) {
			$errors[] = 'شماره‌های مقصد را بررسی کنید.';
		}
		if (!$date || $date->format('Y-m-d\TH:i:s') !== $start) {
			$errors[] = 'تاریخ و ساعت شروع معتبر نیست.';
		}
		if ($interval === false) {
			$errors[] = 'فاصله تماس‌ها باید یک عدد صحیح بزرگ‌تر از صفر باشد.';
		}
		if (!preg_match('/^\+?[0-9]+$/D', $gateway) || !preg_match('/^[0-9]+$/D', $queue)) {
			$errors[] = 'شماره درگاه و شماره صف را بررسی کنید.';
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
			'gateway_not_registered' => 'درگاه در زمان شروع ثبت نشده بود.',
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
