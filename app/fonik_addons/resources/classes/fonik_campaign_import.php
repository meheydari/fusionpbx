<?php

declare(strict_types=1);

final class FonikCampaignImport
{
	private const MAX_BYTES = 2 * 1024 * 1024;
	private const MAX_XML_BYTES = 16 * 1024 * 1024;

	public static function read(array $file): array
	{
		$path = (string) ($file['tmp_name'] ?? '');
		if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($path)
			|| ($file['size'] ?? 0) > self::MAX_BYTES) {
			throw new RuntimeException('فایل معتبر تا ۲ مگابایت انتخاب کنید.');
		}
		$extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
		$values = match ($extension) {
			'txt' => self::text($path),
			'xlsx' => self::spreadsheet($path),
			default => throw new RuntimeException('فرمت فایل باید XLSX یا TXT باشد.'),
		};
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

	private static function spreadsheet(string $path): iterable
	{
		if (!class_exists(ZipArchive::class) || !function_exists('simplexml_load_string')) {
			throw new RuntimeException('خواندن XLSX به افزونه‌های ZIP و SimpleXML نیاز دارد.');
		}
		$zip = new ZipArchive();
		if ($zip->open($path, ZipArchive::RDONLY) !== true) {
			throw new RuntimeException('فایل اکسل معتبر نیست.');
		}
		try {
			$remaining = self::MAX_XML_BYTES;
			$sharedStrings = [];
			if ($zip->locateName('xl/sharedStrings.xml') !== false) {
				$shared = self::xml($zip, 'xl/sharedStrings.xml', $remaining);
				foreach ($shared->si as $entry) {
					$sharedStrings[] = self::cellText($entry);
				}
			}
			$sheets = [];
			for ($index = 0; $index < $zip->numFiles; $index++) {
				$name = $zip->getNameIndex($index);
				if (is_string($name) && preg_match('~^xl/worksheets/sheet[0-9]+\.xml$~D', $name)) {
					$sheets[] = $name;
				}
			}
			if ($sheets === []) {
				throw new RuntimeException('برگه‌ای در فایل اکسل پیدا نشد.');
			}
			natsort($sheets);
			foreach ($sheets as $sheet) {
				$xml = self::xml($zip, $sheet, $remaining);
				foreach ($xml->sheetData->row as $row) {
					foreach ($row->c as $cell) {
						$type = (string) $cell['t'];
						$value = (string) $cell->v;
						yield match ($type) {
							's' => $sharedStrings[(int) $value] ?? '',
							'inlineStr' => self::cellText($cell->is),
							'', 'n' => preg_match('/^9[0-9]{9}$/D', $value) ? '0'.$value : $value,
							default => $value,
						};
					}
				}
			}
		}
		finally {
			$zip->close();
		}
	}

	private static function xml(ZipArchive $zip, string $name, int &$remaining): SimpleXMLElement
	{
		$size = $zip->statName($name)['size'] ?? 0;
		if ($size < 1 || $size > $remaining) {
			throw new RuntimeException('حجم محتوای فایل اکسل از حد مجاز بیشتر است.');
		}
		$remaining -= $size;
		$text = $zip->getFromName($name, $size);
		$xml = $text === false || str_contains($text, "\0") || stripos($text, '<!DOCTYPE') !== false
			? false : simplexml_load_string($text, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
		if ($xml === false) {
			throw new RuntimeException('ساختار فایل اکسل معتبر نیست.');
		}
		return $xml;
	}

	private static function cellText(SimpleXMLElement $cell): string
	{
		$text = (string) $cell->t;
		foreach ($cell->r as $run) {
			$text .= (string) $run->t;
		}
		return $text;
	}
}
