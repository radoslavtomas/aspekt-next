<?php

namespace App\Support\LegacyImport;

final class Registry
{
    public const VERSION = 'M01-M06-v1';

    public const SCHEMA = '2026-11-29-domain-v1';

    /** @var array<string, string> */
    private const COLUMNS = [
        'navigations' => 'name_sk name_en component route position',
        'pages' => 'name_sk name_en body_sk body_en',
        'files' => 'filename filepath filemime filesize',
        'downloads' => 'filename filepath filemime filesize',
        'settings' => 'key value active',
        'translations' => 'key sk en active',
        'order_statuses' => 'status description',
        'order_countries' => 'country_name_sk country_name_en country_iso_code_2 country_iso_code_3',
        'books' => 'user_id title slug subtitle authors editors translation cover teaser body sample links is_product is_ebook eshop_links aspekt_price common_price pages isbn featured home_page published language',
        'blogs' => 'user_id blog_type_id title slug subtitle authors authors_cite feature_img teaser body links featured home_page published language publish_at',
        'events' => 'user_id title slug subtitle feature_img date_start time_start date_end time_end place teaser body links featured home_page published language',
        'people' => 'user_id type_id title slug teaser body links avatar published language',
        'categories' => 'page_id navigation_id is_dynamic name_sk name_en url active position',
        'book_category' => 'book_id category_id',
        'book_file' => 'book_id file_id',
        'book_download' => 'book_id download_id',
        'blog_category' => 'blog_id category_id',
        'blog_file' => 'blog_id file_id',
        'blog_download' => 'blog_id download_id',
        'orders' => 'order_status_id order_total postage product_count primary_email delivery_first_name delivery_last_name delivery_phone delivery_company delivery_street1 delivery_street2 delivery_city delivery_postal_code delivery_country billing_first_name billing_last_name billing_phone billing_company billing_street1 billing_street2 billing_city billing_postal_code billing_country payment_method currency host',
        'order_items' => 'order_id book_id price title qty',
        'order_comments' => 'order_id comment',
    ];

    /** @return list<string> */
    public static function tables(): array
    {
        return array_keys(self::COLUMNS);
    }

    /** @return list<string> */
    public static function sourceColumns(string $table): array
    {
        if (! isset(self::COLUMNS[$table])) {
            throw new ImportFailure('unknown_table');
        }

        return ['id', ...explode(' ', self::COLUMNS[$table]), 'created_at', 'updated_at'];
    }

    /** @return list<string> */
    public static function targetColumns(string $table): array
    {
        $columns = self::sourceColumns($table);
        if (in_array($table, ['books', 'blogs', 'events', 'people'], true)) {
            $columns[] = 'legacy_user_id';
        }
        if ($table === 'books') {
            $columns[] = 'published_at';
        }
        if ($table === 'order_items') {
            $columns[] = 'legacy_book_id';
        }
        if ($table === 'navigations') {
            $columns[] = 'section_key';
        }
        if ($table === 'pages') {
            $columns[] = 'page_key';
        }

        return $columns;
    }

    /** @return array<string, string> */
    public static function foreignKeys(string $table): array
    {
        return match ($table) {
            'blogs' => ['blog_type_id' => 'navigations'],
            'categories' => ['navigation_id' => 'navigations', 'page_id' => 'pages'],
            'orders' => ['delivery_country' => 'order_countries', 'billing_country' => 'order_countries'],
            'order_items', 'order_comments' => ['order_id' => 'orders'],
            'book_category' => ['book_id' => 'books', 'category_id' => 'categories'],
            'book_file' => ['book_id' => 'books', 'file_id' => 'files'],
            'book_download' => ['book_id' => 'books', 'download_id' => 'downloads'],
            'blog_category' => ['blog_id' => 'blogs', 'category_id' => 'categories'],
            'blog_file' => ['blog_id' => 'blogs', 'file_id' => 'files'],
            'blog_download' => ['blog_id' => 'blogs', 'download_id' => 'downloads'],
            default => [],
        };
    }

    /** @return list<string> */
    public static function nullableColumns(string $table): array
    {
        return ['created_at', 'updated_at', ...match ($table) {
            'pages' => ['name_en', 'body_en', 'page_key'],
            'books' => ['user_id', 'legacy_user_id', 'slug', 'subtitle', 'authors', 'editors', 'translation', 'cover', 'teaser', 'body', 'sample', 'links', 'eshop_links', 'aspekt_price', 'common_price', 'pages', 'isbn', 'home_page', 'published_at'],
            'blogs' => ['user_id', 'legacy_user_id', 'slug', 'subtitle', 'authors', 'authors_cite', 'feature_img', 'teaser', 'links', 'home_page', 'publish_at'],
            'events' => ['user_id', 'legacy_user_id', 'slug', 'subtitle', 'feature_img', 'date_start', 'date_end', 'time_start', 'time_end', 'place', 'teaser', 'links', 'home_page'],
            'people' => ['user_id', 'legacy_user_id', 'slug', 'links', 'avatar'],
            'categories' => ['page_id'],
            'orders' => ['postage', 'delivery_phone', 'delivery_company', 'delivery_street2', 'billing_first_name', 'billing_last_name', 'billing_phone', 'billing_company', 'billing_street1', 'billing_street2', 'billing_city', 'billing_postal_code', 'payment_method', 'host'],
            'order_items' => ['book_id', 'legacy_book_id'],
            default => [],
        }];
    }

    public static function isLongText(string $column): bool
    {
        return in_array($column, ['teaser', 'body', 'body_sk', 'body_en', 'sample', 'links', 'value', 'sk', 'en', 'comment'], true);
    }

    public static function isPivot(string $table): bool
    {
        return str_starts_with($table, 'book_') || str_starts_with($table, 'blog_');
    }

    public static function isInteger(string $column): bool
    {
        return in_array($column, ['id', 'user_id', 'legacy_user_id', 'legacy_book_id', 'blog_type_id', 'type_id', 'page_id', 'navigation_id', 'book_id', 'blog_id', 'file_id', 'download_id', 'category_id', 'order_id', 'delivery_country', 'billing_country', 'position', 'filesize', 'aspekt_price', 'common_price', 'pages', 'order_total', 'postage', 'product_count', 'price', 'qty'], true);
    }

    public static function isBoolean(string $column): bool
    {
        return in_array($column, ['active', 'featured', 'home_page', 'published', 'is_product', 'is_ebook', 'is_dynamic'], true);
    }

    /** @return list<string> */
    public static function richFields(string $table): array
    {
        return match ($table) {
            'pages' => ['body_sk', 'body_en'],
            'books' => ['teaser', 'body', 'sample', 'links'],
            'blogs', 'events', 'people' => ['teaser', 'body', 'links'],
            'translations' => ['sk', 'en'],
            default => [],
        };
    }
}
