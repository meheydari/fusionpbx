<?php

declare(strict_types=1);

final class FonikAddonsValidator
{
	public const DEFAULT_CALLBACK_TTL_MINUTES = 1440;
	public const CALLBACK_TTL_OPTIONS = [
		60 => '۱ ساعت',
		120 => '۲ ساعت',
		240 => '۴ ساعت',
		1440 => '۱ روز',
	];

	private const INVALID_CALLBACK_TTL = 'مدت اعتبار تماس بازگشتی را از گزینه‌های مجاز انتخاب کنید.';
	/** @param array<string, mixed> $input
	 *  @return array<string, mixed>
	 */
	public static function clickToCall(array $input): array
	{
		return [
			'enabled' => self::boolean($input['enabled'] ?? false),
			'has_record' => self::boolean($input['has_record'] ?? false),
		];
	}

	/** @param array<string, mixed> $input
	 *  @return array{payload: array<string, mixed>, errors: list<string>}
	 */
	public static function popup(array $input): array
	{
		$popupType = strtoupper(trim((string) ($input['popup_type'] ?? 'API')));
		$apiMethod = strtoupper(trim((string) ($input['api_method'] ?? 'POST')));
		$direction = strtoupper(trim((string) ($input['direction'] ?? 'BOTH')));
		$fields = [];
		$errors = [];

		$labels = [
			'external_number' => 'external_number_label',
			'internal_number' => 'internal_number_label',
			'call_type' => 'call_type_label',
			'date' => 'date_label',
			'call_id' => 'call_id_label',
		];
		$selected = 0;
		foreach ($labels as $flag => $label) {
			$fields[$flag] = self::boolean($input[$flag] ?? false);
			$fields[$label] = self::nullableString($input[$label] ?? null);
			if ($fields[$flag]) {
				$selected++;
				if ($fields[$label] === null) {
					$errors[] = 'نام فیلد مربوط به '.str_replace('_', ' ', $flag).' الزامی است.';
				}
			}
		}
		$fields['api_key_popup_label'] = self::nullableString($input['api_key_popup_label'] ?? null);

		if (!in_array($popupType, ['API', 'SOCKET'], true)) {
			$errors[] = 'نوع Popup باید API یا SOCKET باشد.';
		}
		if (!in_array($apiMethod, ['GET', 'POST'], true)) {
			$errors[] = 'متد ارسال Popup باید GET یا POST باشد.';
		}
		if (!in_array($direction, ['INBOUND', 'OUTBOUND', 'BOTH'], true)) {
			$errors[] = 'جهت تماس Popup معتبر نیست.';
		}
		if ($selected < 2) {
			$errors[] = 'حداقل دو فیلد Popup باید فعال باشند.';
		}
		if ($fields['api_key_popup_label'] === null) {
			$errors[] = 'نام فیلد کلید اختصاصی Popup الزامی است.';
		}
		if (trim((string) ($input['api_key_popup'] ?? '')) === '') {
			$errors[] = 'کلید اختصاصی Popup الزامی است.';
		}

		$apiUrl = self::nullableString($input['api_url'] ?? null);
		$wsUrl = self::nullableString($input['ws_url'] ?? null);
		if ($popupType === 'API' && ($apiUrl === null || filter_var($apiUrl, FILTER_VALIDATE_URL) === false)) {
			$errors[] = 'برای Popup نوع API یک api_url معتبر الزامی است.';
		}
		if ($popupType === 'SOCKET' && $wsUrl === null) {
			$errors[] = 'برای Popup نوع SOCKET مقدار ws_url الزامی است.';
		}

		return [
			'payload' => [
				'enabled' => self::boolean($input['enabled'] ?? false),
				'popup_type' => $popupType,
				'api_key_popup' => trim((string) ($input['api_key_popup'] ?? '')),
				'ws_url' => $popupType === 'SOCKET' ? $wsUrl : null,
				'api_url' => $popupType === 'API' ? $apiUrl : null,
				'direction' => $direction,
				'api_method' => $apiMethod,
				'fields' => $fields,
			],
			'errors' => $errors,
		];
	}

	/** @param array<string, mixed> $input
	 *  @return array{payload: array<string, mixed>, errors: list<string>}
	 */
	public static function callback(array $input, ?array $allowedFlags = null, array $current = []): array
	{
		$allowedFlags ??= ['has_in_call_back', 'has_out_call_back', 'has_normal_call_back'];
		$ttl = self::callbackTtl($input['callback_ttl_minutes'] ?? null, self::CALLBACK_TTL_OPTIONS);
		$payload = [
			'enabled' => self::boolean($input['enabled'] ?? false),
		];
		foreach (['has_in_call_back', 'has_out_call_back', 'has_normal_call_back'] as $flag) {
			$payload[$flag] = in_array($flag, $allowedFlags, true)
				? self::boolean($input[$flag] ?? false)
				: self::boolean($current[$flag] ?? false);
		}

		if ($ttl !== null) {
			$payload['callback_ttl_minutes'] = $ttl;
		}

		return [
			'payload' => $payload,
			'errors' => $ttl === null ? [self::INVALID_CALLBACK_TTL] : [],
		];
	}

	/**
	 * @param array<string, mixed> $input
	 * @param array<int, string> $ttlOptions
	 * @return array{payload: array<string, mixed>, errors: list<string>}
	 */
	public static function secureCall(array $input, array $ttlOptions): array
	{
		$ttl = self::callbackTtl($input['callback_ttl_minutes'] ?? null, $ttlOptions);
		$payload = [
			'enabled' => self::boolean($input['enabled'] ?? false),
			'has_record' => self::boolean($input['has_record'] ?? false),
		];
		if ($ttl !== null) {
			$payload['callback_ttl_minutes'] = $ttl;
		}

		return [
			'payload' => $payload,
			'errors' => $ttl === null ? [self::INVALID_CALLBACK_TTL] : [],
		];
	}

	private static function callbackTtl(mixed $value, array $options): ?int
	{
		$minutes = (is_string($value) || is_int($value)) ? filter_var($value, FILTER_VALIDATE_INT) : false;

		return $minutes !== false && isset($options[$minutes]) ? $minutes : null;
	}

	/** @param array<string, mixed> $input
	 *  @return array{payload: array<string, mixed>, errors: list<string>}
	 */
	public static function recordingNotify(array $input): array
	{
		$deliveryType = strtoupper(trim((string) ($input['delivery_type'] ?? 'AI')));
		$webhookMethod = strtoupper(trim((string) ($input['webhook_method'] ?? 'POST')));
		$errors = [];
		$fields = [];
		$fieldNames = ['call_id', 'external_number', 'internal_number', 'call_type', 'date'];

		if (!in_array($deliveryType, ['AI', 'WEBHOOK', 'BOTH'], true)) {
			$errors[] = 'نوع ارسال اعلان رکورد معتبر نیست.';
		}
		if (!in_array($webhookMethod, ['GET', 'POST'], true)) {
			$errors[] = 'روش درخواست وب‌هوک معتبر نیست.';
		}

		foreach ($fieldNames as $fieldName) {
			$fields[$fieldName] = self::boolean($input[$fieldName] ?? false);
			$fields[$fieldName.'_label'] = self::nullableString($input[$fieldName.'_label'] ?? null);
			if ($fields[$fieldName] && $fields[$fieldName.'_label'] === null) {
				$errors[] = 'نام فیلد '.str_replace('_', ' ', $fieldName).' الزامی است.';
			}
		}

		$webhookUrl = self::nullableString($input['webhook_url'] ?? null);
		$webhookApiKey = self::nullableString($input['webhook_api_key'] ?? null);
		$fields['webhook_api_key_label'] = self::nullableString($input['webhook_api_key_label'] ?? null);
		if (in_array($deliveryType, ['WEBHOOK', 'BOTH'], true) && ($webhookUrl === null || filter_var($webhookUrl, FILTER_VALIDATE_URL) === false)) {
			$errors[] = 'آدرس وب‌هوک معتبر الزامی است.';
		}
		if ($webhookApiKey !== null && $fields['webhook_api_key_label'] === null) {
			$errors[] = 'نام فیلد کلید وب‌هوک الزامی است.';
		}

		return [
			'payload' => [
				'enabled' => self::boolean($input['enabled'] ?? false),
				'delivery_type' => $deliveryType,
				'webhook_url' => $webhookUrl,
				'webhook_method' => $webhookMethod,
				'webhook_api_key' => $webhookApiKey,
				'fields' => $fields,
			],
			'errors' => $errors,
		];
	}

	private static function boolean(mixed $value): bool
	{
		return filter_var($value, FILTER_VALIDATE_BOOLEAN);
	}

	private static function nullableString(mixed $value): ?string
	{
		$value = trim((string) $value);
		return $value === '' ? null : $value;
	}
}
