<?php

namespace App\Data\PublicContent;

use App\Support\Media\StoragePath;
use App\Support\PublicContent\UrlPolicy;

/**
 * Exact transport schema, not an authorization/deserialization factory.
 * Validating an array does not produce a DTO or certify HTML/media as trusted.
 */
final class ContractSchema
{
    /** @return array<string, array<string, string>> */
    public static function definitions(): array
    {
        $common = ['id' => 'id', 'title' => 'text', 'subtitle' => '?text', 'url' => '?internal', 'language' => 'language', 'teaser' => '?RichValue', 'image' => '?PublicAsset'];
        $book = $common + ['authors' => '?text', 'isProduct' => 'boolean', 'isEbook' => 'boolean', 'aspektPriceCents' => '?decimal'];
        $blog = $common + ['authors' => '?text', 'sectionKey' => 'key'];
        $event = $common + ['dateStart' => '?date', 'dateEnd' => '?date', 'timeStart' => '?time', 'timeEnd' => '?time', 'place' => '?text'];
        $person = ['id' => 'id', 'title' => 'text', 'url' => '?internal', 'language' => 'language', 'teaser' => 'RichValue', 'image' => '?PublicAsset', 'typeId' => 'integer'];
        $page = ['id' => 'id', 'nameSk' => 'text', 'nameEn' => '?text', 'url' => '?internal'];

        return [
            'RichValue' => ['html' => 'text', 'policy' => 'fingerprint'],
            'PublicAsset' => ['id' => 'id', 'kind' => 'assetKind', 'url' => 'mediaUrl', 'name' => '?text', 'mime' => '?text', 'bytes' => '?decimal', 'width' => '?positive', 'height' => '?positive', 'alt' => '?text'],
            'PublicLink' => ['label' => 'text', 'url' => 'link', 'external' => 'boolean'],
            'BookList' => $book,
            'BookDetail' => $book + ['editors' => '?text', 'translation' => '?text', 'body' => '?RichValue', 'sample' => '?RichValue', 'links' => '?RichValue', 'commonPriceCents' => '?decimal', 'pages' => '?positive', 'isbn' => '?text', 'retailerLinks' => 'PublicLink[]', 'files' => 'PublicAsset[]', 'downloads' => 'PublicAsset[]'],
            'BlogList' => $blog,
            'BlogDetail' => $blog + ['authorsCite' => '?text', 'body' => 'RichValue', 'links' => '?RichValue', 'files' => 'PublicAsset[]', 'downloads' => 'PublicAsset[]'],
            'EventList' => $event,
            'EventDetail' => $event + ['body' => 'RichValue', 'links' => '?RichValue'],
            'PersonList' => $person,
            'PersonDetail' => $person + ['body' => 'RichValue', 'links' => '?RichValue'],
            'PageList' => $page,
            'PageDetail' => $page + ['bodySk' => 'RichValue', 'bodyEn' => '?RichValue'],
            'Category' => ['id' => 'id', 'sectionKey' => 'key', 'nameSk' => 'text', 'nameEn' => 'text', 'url' => '?internal', 'position' => 'integer', 'dynamic' => 'boolean'],
            'Navigation' => ['sectionKey' => 'key', 'nameSk' => 'text', 'nameEn' => 'text', 'url' => '?internal', 'position' => 'integer', 'categories' => 'Category[]'],
        ];
    }

    private static function mediaUrl(string $value): bool
    {
        $key = StoragePath::normalize($value);

        return $key !== null && $value === '/storage/'.StoragePath::encode($key);
    }

    /** @param array<string, mixed> $data */
    public static function assert(string $shape, array $data): void
    {
        $fields = self::definitions()[$shape] ?? throw new \InvalidArgumentException('unknown_public_shape');
        if (count($fields) !== count($data) || array_diff_key($fields, $data) !== [] || array_diff_key($data, $fields) !== []) {
            throw new \InvalidArgumentException('invalid_public_shape');
        }
        foreach ($fields as $key => $type) {
            if (! self::matches($type, $data[$key])) {
                throw new \InvalidArgumentException('invalid_public_field');
            }
        }
    }

    private static function matches(string $type, mixed $value): bool
    {
        if (str_starts_with($type, '?')) {
            return $value === null || self::matches(substr($type, 1), $value);
        }
        if (str_ends_with($type, '[]')) {
            if (! is_array($value) || ! array_is_list($value)) {
                return false;
            }
            foreach ($value as $item) {
                if (! self::matches(substr($type, 0, -2), $item)) {
                    return false;
                }
            }

            return true;
        }
        if (isset(self::definitions()[$type])) {
            if (! is_array($value)) {
                return false;
            }
            self::assert($type, $value);

            return true;
        }
        if ($type === 'boolean') {
            return is_bool($value);
        }
        if (in_array($type, ['integer', 'positive'], true)) {
            return is_int($value) && ($type !== 'positive' || $value > 0) && abs($value) <= 9007199254740991;
        }
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            return false;
        }

        return match ($type) {
            'text' => true,
            'id' => preg_match('/^[1-9][0-9]{0,19}$/D', $value) === 1 && self::withinUnsignedBigint($value),
            'decimal' => preg_match('/^(0|[1-9][0-9]{0,19})$/D', $value) === 1 && self::withinUnsignedBigint($value),
            'language' => in_array($value, ['', 'sk', 'en'], true),
            'key' => preg_match('/^[a-z][a-z0-9-]{0,63}$/D', $value) === 1,
            'fingerprint' => preg_match('/^rcm1-[a-f0-9]{64}$/D', $value) === 1,
            'assetKind' => in_array($value, ['file', 'download', 'image'], true),
            'date' => self::date($value),
            'time' => preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]$/D', $value) === 1,
            'internal' => (new UrlPolicy)->internalRoute($value)->url !== null,
            'link' => (new UrlPolicy)->publicLink($value)->url !== null,
            'mediaUrl' => self::mediaUrl($value),
            default => false,
        };
    }

    private static function withinUnsignedBigint(string $value): bool
    {
        return strlen($value) < 20 || strcmp($value, '18446744073709551615') <= 0;
    }

    private static function date(string $value): bool
    {
        return preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    public static function typescript(): string
    {
        $out = "export type DecimalString = `\${bigint}`\nexport type ContentLanguage = '' | 'sk' | 'en'\n";
        $atoms = ['text' => 'string', 'key' => 'string', 'id' => 'DecimalString', 'decimal' => 'DecimalString', 'language' => 'ContentLanguage', 'fingerprint' => 'string', 'assetKind' => "'file' | 'download' | 'image'", 'boolean' => 'boolean', 'integer' => 'number', 'positive' => 'number', 'date' => 'string', 'time' => 'string', 'internal' => 'string', 'link' => 'string', 'mediaUrl' => 'string'];
        foreach (self::definitions() as $name => $fields) {
            $out .= "export interface $name {\n";
            foreach ($fields as $key => $type) {
                $nullable = str_starts_with($type, '?');
                $base = $nullable ? substr($type, 1) : $type;
                $ts = $atoms[$base] ?? $base;
                $out .= "    $key: $ts".($nullable ? ' | null' : '')."\n";
            }
            $out .= "}\n";
        }

        return $out;
    }
}
