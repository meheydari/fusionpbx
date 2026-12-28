<?php

declare(strict_types=1);

final class FonikCampaignImport
{
	private const MAX_BYTES = 2 * 1024 * 1024;

	public static function read(array $file): array
	{
		$path = (string) ($file['tmp_name'] ?? '');
		if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($path)
			|| ($file['size'] ?? 0) > self::MAX_BYTES) {
			throw new RuntimeException('فایل معتبر تا ۲ مگابایت انتخاب کنید.');
		}
		$extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
		if ($extension !== 'txt') {
			throw new RuntimeException('فرمت فایل باید TXT باشد.');
		}
		$values = self::text($path);
		$numbers = [];
		$invalid = 0;
		$duplicates = 0;
		foreach ($values as $value) {
			foreach (preg_split('/[\s,،.]+/u', FonikCampaign::digits($value), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $number) {
				if (!preg_match('/^09[0-9]{9}$/D', $number)) {
					$invalid++;
				}
				elseif (isset($numbers[$number])) {
					$duplicates++;
				}
				else {
					$numbers[$number] = $number;
					if (count($numbers) > 10000) {
						throw new RuntimeException('هر فایل حداکثر می‌تواند ۱۰٬۰۰۰ شماره معتبر داشته باشد.');
					}
				}
			}
		}
		return ['numbers' => array_values($numbers), 'invalid' => $invalid, 'duplicates' => $duplicates];
	}

	private static function text(string $path): array
	{
		$text = file_get_contents($path);
		if ($text === false || preg_match('//u', $text) !== 1 || str_contains($text, "\0")) {
			throw new RuntimeException('فایل TXT را با کدگذاری UTF-8 ذخیره کنید.');
		}
		return [str_starts_with($text, "\xef\xbb\xbf") ? substr($text, 3) : $text];
	}

}
