<?php

namespace App\Support\LegacyImport;

final class Canonical
{
    /** @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function row(string $table, array $row, bool $target = false): array
    {
        $columns = $target ? Registry::targetColumns($table) : Registry::sourceColumns($table);
        if (array_diff(array_keys($row), $columns) || array_diff($columns, array_keys($row))) {
            throw new ImportFailure('column_contract');
        }
        $result = [];
        foreach ($columns as $column) {
            $value = $row[$column];
            if ($value === null) {
                if (! in_array($column, Registry::nullableColumns($table), true)) {
                    throw new ImportFailure('nullability_contract');
                }
                $result[$column] = null;

                continue;
            }
            if (Registry::isInteger($column) || Registry::isBoolean($column)) {
                $value = self::integer(Registry::isBoolean($column) && is_bool($value) ? (int) $value : $value);
                if (Registry::isBoolean($column) && ! in_array($value, [0, 1], true)) {
                    throw new ImportFailure('boolean_contract');
                }
                if (in_array($column, ['aspekt_price', 'common_price', 'price', 'postage', 'order_total', 'filesize', 'product_count'], true) && $value < 0) {
                    throw new ImportFailure('negative_amount');
                }
                if (in_array($column, ['qty', 'pages', 'id'], true) && $value <= 0) {
                    throw new ImportFailure('positive_integer_required');
                }
                if (in_array($column, ['qty', 'pages', 'position', 'type_id', 'product_count'], true) && ($value > 2147483647 || $value < -2147483648)) {
                    throw new ImportFailure('integer_overflow');
                }
                if (Registry::isInteger($column) && ! in_array($column, ['user_id', 'legacy_user_id', 'position', 'type_id'], true) && $value < 0) {
                    throw new ImportFailure('negative_identifier');
                }
            } elseif ($column === 'eshop_links') {
                $value = self::json($value);
            } elseif (! is_string($value)) {
                throw new ImportFailure('string_contract');
            } elseif (! Registry::isLongText($column) && mb_strlen($value) > 255) {
                throw new ImportFailure('string_length_contract');
            } elseif (in_array($column, ['created_at', 'updated_at', 'publish_at', 'published_at'], true)) {
                self::date($value, 'Y-m-d H:i:s');
            } elseif (in_array($column, ['date_start', 'date_end'], true)) {
                self::date($value, 'Y-m-d');
            } elseif (in_array($column, ['time_start', 'time_end'], true)) {
                self::date($value, 'H:i:s');
            }
            $result[$column] = $value;
            if ($column === 'language' && ! in_array($value, ['', 'sk', 'en'], true)) {
                throw new ImportFailure('unsupported_content_locale');
            }
        }
        if (! isset($result['id'])) {
            throw new ImportFailure('missing_source_identity');
        }
        ksort($result);

        return $result;
    }

    public static function integer(mixed $value): int
    {
        if (! is_int($value) && (! is_string($value) || ! preg_match('/^-?(0|[1-9][0-9]*)$/D', $value))) {
            throw new ImportFailure('integer_contract');
        }
        $integer = filter_var($value, FILTER_VALIDATE_INT);
        if ($integer === false) {
            throw new ImportFailure('integer_overflow');
        }

        return $integer;
    }

    private static function date(string $value, string $format): void
    {
        $date = \DateTimeImmutable::createFromFormat('!'.$format, $value);
        if ($date === false || $date->format($format) !== $value) {
            throw new ImportFailure('date_contract');
        }
    }

    public static function json(mixed $value): mixed
    {
        try {
            if (is_string($value)) {
                $value = json_decode($value, false, 512, JSON_THROW_ON_ERROR);
            }
            if (! is_array($value) && ! is_object($value)) {
                throw new ImportFailure('json_shape');
            }

            return self::sort($value);
        } catch (\JsonException) {
            throw new ImportFailure('invalid_json');
        }
    }

    public static function encode(mixed $value): string
    {
        try {
            return json_encode(self::sort($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (\JsonException) {
            throw new ImportFailure('encoding_contract');
        }
    }

    private static function sort(mixed $value): mixed
    {
        if (is_float($value)) {
            throw new ImportFailure('unsupported_json_number');
        }
        if (is_object($value)) {
            $properties = get_object_vars($value);
            ksort($properties);
            foreach ($properties as &$property) {
                $property = self::sort($property);
            }

            return (object) $properties;
        }
        if (is_array($value)) {
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map(self::sort(...), $value);
        }

        return $value;
    }
}
