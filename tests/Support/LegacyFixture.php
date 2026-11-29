<?php

namespace Tests\Support;

use App\Support\LegacyImport\Canonical;
use App\Support\LegacyImport\ImportFailure;
use App\Support\LegacyImport\Manifest;
use App\Support\LegacyImport\Registry;
use App\Support\LegacyImport\RichContentTransformer;
use App\Support\LegacyImport\Source;

final class LegacyFixture implements RichContentTransformer, Source
{
    /** @var array<string, array<int, array<string, mixed>>> */
    public array $data = [];

    public const KEY = 'synthetic-test-only-hmac-key-32-bytes-minimum';

    public function __construct()
    {
        foreach (Registry::tables() as $table) {
            $this->data[$table] = [];
        }
        $this->add('navigations', ['id' => 4, 'name_sk' => 'Test', 'name_en' => 'Test', 'component' => 'Test', 'route' => 'test', 'position' => -1]);
        $this->add('order_statuses', ['id' => 7, 'status' => 'archived', 'description' => 'Test']);
        $this->add('order_countries', ['id' => 703, 'country_name_sk' => 'Test', 'country_name_en' => 'Test', 'country_iso_code_2' => 'SK', 'country_iso_code_3' => 'SVK']);
        $this->add('books', ['id' => 5, 'user_id' => -7, 'title' => 'Synthetic book', 'slug' => 'synthetic', 'is_product' => 0, 'is_ebook' => 0, 'featured' => 0, 'home_page' => 0, 'published' => 1, 'language' => '', 'common_price' => null, 'aspekt_price' => 0, 'eshop_links' => '[{"url":"synthetic","label":"test"}]']);
        $this->add('orders', ['id' => 31, 'order_status_id' => 'archived', 'order_total' => 246, 'postage' => null, 'product_count' => 1, 'primary_email' => 'fixture@example.invalid', 'delivery_first_name' => '', 'delivery_last_name' => '', 'delivery_street1' => '', 'delivery_city' => '', 'delivery_postal_code' => '', 'delivery_country' => 703, 'billing_country' => 703, 'currency' => 'EUR']);
        $this->add('order_items', ['id' => 51, 'order_id' => 31, 'book_id' => 999, 'price' => 123, 'title' => 'Immutable snapshot', 'qty' => 2]);
        $this->add('order_comments', ['id' => 61, 'order_id' => 31, 'comment' => 'Synthetic only']);
    }

    /** @param array<string, mixed> $overrides */
    public function add(string $table, array $overrides): void
    {
        $row = array_fill_keys(Registry::sourceColumns($table), null);
        $row['created_at'] = '2020-01-02 03:04:05';
        $row['updated_at'] = null;
        $row = array_replace($row, $overrides);
        $this->data[$table][$row['id']] = $row;
    }

    public function rows(string $table): iterable
    {
        return array_values($this->data[$table]);
    }

    public function version(): string
    {
        return 'synthetic-approved-v1';
    }

    public function transform(string $table, string $column, string $value): string
    {
        // Explicit synthetic fixture transformer, never installed in the application container.
        if (str_contains($value, '<') || str_contains($value, '>')) {
            throw new ImportFailure('synthetic_html_rejected');
        }

        return $value;
    }

    /** @return array<string, mixed> */
    public function manifestData(): array
    {
        $inventory = [];
        $highWater = [];
        foreach (Registry::tables() as $table) {
            $inventory[$table] = [];
            foreach ($this->data[$table] as $id => $row) {
                $inventory[$table][$id] = Canonical::row($table, $row);
            }
            ksort($inventory[$table], SORT_NUMERIC);
            $highWater[$table] = $inventory[$table] ? max(array_keys($inventory[$table])) + 10 : 10;
        }

        return [
            'namespace' => 'synthetic-aspekt',
            'snapshot_digest' => hash('sha256', 'synthetic-snapshot'),
            'snapshot_approval_ref' => 'fixture-snapshot',
            'policy_version' => Registry::VERSION,
            'approval_ref' => 'fixture-operator',
            'timezone' => 'UTC', 'export_timezone' => 'UTC',
            'book_date_policy' => 'created_at', 'book_dates' => [],
            'navigation_keys' => [4 => 'books'], 'page_keys' => [],
            'authors' => [], 'approved_author_ids' => [],
            'slug_resolutions' => [], 'slug_approval_ref' => 'fixture-slugs',
            'exceptions' => [], 'high_water' => $highWater,
            'pii_policy' => ['approval_ref' => 'fixture-retention', 'retain_order_snapshots' => true, 'retain_host' => false],
            'settings_keys' => [],
            'transformer_version' => $this->version(), 'transformer_approval_ref' => 'fixture-content',
            'inventory_hmac' => hash_hmac('sha256', Canonical::encode($inventory), self::KEY),
        ];
    }

    public function manifest(): Manifest
    {
        return new Manifest($this->manifestData());
    }
}
