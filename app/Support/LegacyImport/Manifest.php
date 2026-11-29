<?php

namespace App\Support\LegacyImport;

final readonly class Manifest
{
    /** @param array<string, mixed> $data */
    public function __construct(public array $data)
    {
        $required = ['namespace', 'snapshot_digest', 'snapshot_approval_ref', 'policy_version', 'approval_ref', 'timezone', 'export_timezone', 'book_date_policy', 'book_dates', 'navigation_keys', 'page_keys', 'authors', 'approved_author_ids', 'slug_resolutions', 'slug_approval_ref', 'exceptions', 'high_water', 'pii_policy', 'settings_keys', 'transformer_version', 'transformer_approval_ref', 'inventory_hmac'];
        if (array_diff(array_keys($data), $required) || array_diff($required, array_keys($data))) {
            throw new ImportFailure('manifest_fields');
        }
        foreach (['namespace', 'snapshot_approval_ref', 'policy_version', 'approval_ref', 'slug_approval_ref', 'transformer_version', 'transformer_approval_ref'] as $key) {
            self::reference($data[$key]);
        }
        foreach (['snapshot_digest', 'inventory_hmac'] as $key) {
            if (! is_string($data[$key]) || ! preg_match('/^[a-f0-9]{64}$/D', $data[$key])) {
                throw new ImportFailure('manifest_digest');
            }
        }
        if ($data['policy_version'] !== Registry::VERSION || ! in_array($data['book_date_policy'], ['created_at', 'explicit_map'], true)) {
            throw new ImportFailure('manifest_policy');
        }
        foreach (['timezone', 'export_timezone'] as $key) {
            if (! is_string($data[$key]) || ! in_array($data[$key], \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
                throw new ImportFailure('timezone_approval');
            }
        }
        // No conversion is guessed. Different zones need a separately reviewed converter.
        if ($data['timezone'] !== $data['export_timezone']) {
            throw new ImportFailure('timezone_conversion_adapter_required');
        }
        if ($data['timezone'] !== 'UTC') {
            throw new ImportFailure('timezone_conversion_adapter_required');
        }
        foreach (['book_dates', 'navigation_keys', 'page_keys', 'authors', 'approved_author_ids', 'slug_resolutions', 'exceptions', 'high_water', 'settings_keys', 'pii_policy'] as $key) {
            if (! is_array($data[$key])) {
                throw new ImportFailure('manifest_object');
            }
        }
        if (array_diff(Registry::tables(), array_keys($data['high_water'])) || array_diff(array_keys($data['high_water']), Registry::tables())) {
            throw new ImportFailure('high_water_contract');
        }
        foreach ($data['high_water'] as $value) {
            if (Canonical::integer($value) < 1) {
                throw new ImportFailure('high_water_contract');
            }
        }
        foreach (['navigation_keys', 'page_keys'] as $key) {
            foreach ($data[$key] as $id => $value) {
                if (Canonical::integer($id) < 1) {
                    throw new ImportFailure('manifest_identity');
                }
                self::reference($value);
            }
            if (count(array_unique($data[$key])) !== count($data[$key])) {
                throw new ImportFailure('duplicate_machine_key');
            }
        }
        if (! array_is_list($data['approved_author_ids'])) {
            throw new ImportFailure('author_approval');
        }
        foreach ($data['approved_author_ids'] as $targetId) {
            if (! is_int($targetId) || $targetId < 1) {
                throw new ImportFailure('author_approval');
            }
        }
        foreach ($data['authors'] as $sourceId => $targetId) {
            Canonical::integer($sourceId);
            if (! is_int($targetId) || $targetId < 1 || ! in_array($targetId, $data['approved_author_ids'], true)) {
                throw new ImportFailure('author_approval');
            }
        }
        $pii = $data['pii_policy'];
        if (count($pii) !== 3 || array_diff(array_keys($pii), ['approval_ref', 'retain_order_snapshots', 'retain_host']) || ($pii['retain_order_snapshots'] ?? null) !== true || ! is_bool($pii['retain_host'] ?? null)) {
            throw new ImportFailure('pii_retention_approval');
        }
        self::reference($pii['approval_ref']);
        foreach ($data['exceptions'] as $table => $resolutions) {
            if (! Registry::isPivot($table) || ! in_array($table, Registry::tables(), true) || ! is_array($resolutions)) {
                throw new ImportFailure('exception_contract');
            }
            foreach ($resolutions as $id => $resolution) {
                Canonical::integer($id);
                if (! is_array($resolution) || count($resolution) !== 2 || array_diff(array_keys($resolution), ['disposition', 'approval_ref']) || ($resolution['disposition'] ?? null) !== 'quarantine') {
                    throw new ImportFailure('exception_contract');
                }
                self::reference($resolution['approval_ref']);
            }
        }
        foreach ($data['settings_keys'] as $classification) {
            if ($classification !== 'restricted') {
                throw new ImportFailure('setting_classification');
            }
        }
        foreach ($data['slug_resolutions'] as $table => $resolutions) {
            if (! in_array($table, ['books', 'blogs', 'events', 'people'], true) || ! is_array($resolutions)) {
                throw new ImportFailure('slug_resolution_contract');
            }
            foreach ($resolutions as $id => $slug) {
                Canonical::integer($id);
                if (! is_string($slug) || $slug === '' || strlen($slug) > 255) {
                    throw new ImportFailure('slug_resolution_contract');
                }
            }
        }
    }

    public static function reference(mixed $value): void
    {
        if (! is_string($value) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,99}$/D', $value)) {
            throw new ImportFailure('approval_reference');
        }
    }

    /** @return array<string, mixed> */
    public function policy(): array
    {
        $policy = $this->data;
        unset($policy['inventory_hmac']);

        return $policy;
    }
}
