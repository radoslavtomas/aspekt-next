<?php

namespace Tests\Unit;

use App\Data\PublicContent\BookDetail;
use App\Data\PublicContent\ContractSchema;
use App\Data\PublicContent\RichValue;
use App\Support\PublicContent\ApprovedRecord;
use App\Support\PublicContent\Decimal;
use App\Support\PublicContent\PageLanguageSelection;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class PublicSchemaTest extends TestCase
{
    public function test_every_shape_rejects_extra_missing_and_nonnullable_null_fields(): void
    {
        foreach (ContractSchema::definitions() as $name => $fields) {
            $valid = $this->fixture($name);
            ContractSchema::assert($name, $valid);
            $this->assertInvalid($name, $valid + ['privateField' => 'synthetic']);
            foreach ($fields as $key => $type) {
                $missing = $valid;
                unset($missing[$key]);
                $this->assertInvalid($name, $missing);
                $null = [...$valid, $key => null];
                if (str_starts_with($type, '?')) {
                    ContractSchema::assert($name, $null);
                    $this->addToAssertionCount(1);
                } else {
                    $this->assertInvalid($name, $null);
                }
            }
        }
    }

    public function test_exact_frozen_inventory_and_generated_shell_contract_remain_present(): void
    {
        $definitions = ContractSchema::definitions();
        $this->assertSame(['RichValue', 'PublicAsset', 'PublicLink', 'BookList', 'BookDetail', 'BlogList', 'BlogDetail', 'EventList', 'EventDetail', 'PersonList', 'PersonDetail', 'PageList', 'PageDetail', 'Category', 'Navigation'], array_keys($definitions));
        $this->assertSame(['id', 'title', 'subtitle', 'url', 'language', 'teaser', 'image', 'authors', 'isProduct', 'isEbook', 'aspektPriceCents', 'editors', 'translation', 'body', 'sample', 'links', 'commonPriceCents', 'pages', 'isbn', 'retailerLinks', 'files', 'downloads'], array_keys($definitions['BookDetail']));
        $this->assertSame(['id', 'title', 'subtitle', 'url', 'language', 'teaser', 'image', 'authors', 'sectionKey', 'authorsCite', 'body', 'links', 'files', 'downloads'], array_keys($definitions['BlogDetail']));
        $this->assertSame(['id', 'title', 'subtitle', 'url', 'language', 'teaser', 'image', 'dateStart', 'dateEnd', 'timeStart', 'timeEnd', 'place', 'body', 'links'], array_keys($definitions['EventDetail']));
        $this->assertSame(['id', 'title', 'url', 'language', 'teaser', 'image', 'typeId', 'body', 'links'], array_keys($definitions['PersonDetail']));
        $this->assertSame(['id', 'nameSk', 'nameEn', 'url', 'bodySk', 'bodyEn'], array_keys($definitions['PageDetail']));
        $generated = file_get_contents(dirname(__DIR__, 2).'/resources/js/types/generated.ts');
        $this->assertStringContainsString("export interface SharedProps {\n    locale: Locale\n    shell: ShellCopy\n}", $generated);
        $this->assertStringContainsString(ContractSchema::typescript(), $generated);
    }

    public function test_invalid_decimal_dates_times_and_nested_extras_cannot_pass_shape_validation(): void
    {
        foreach ([0, -1, 1.0, '01', '+1', '1e3', '18446744073709551616', '9007199254740993.0'] as $bad) {
            $this->assertInvalid('BookList', [...$this->fixture('BookList'), 'id' => $bad]);
        }
        foreach (['2025-02-29', '0000-01-01', '2026-1-01', '2026-04-31', '2026-01-01T00:00:00Z'] as $bad) {
            $this->assertInvalid('EventList', [...$this->fixture('EventList'), 'dateStart' => $bad]);
        }
        foreach (['24:00:00', '12:60:00', '12:00', '12:00:60', '00:00:00Z'] as $bad) {
            $this->assertInvalid('EventList', [...$this->fixture('EventList'), 'timeEnd' => $bad]);
        }
        $this->assertInvalid('BlogDetail', [...$this->fixture('BlogDetail'), 'body' => [...$this->fixture('RichValue'), 'assets' => []]]);
        foreach (['0', '9007199254740993', '18446744073709551615'] as $decimal) {
            $this->assertSame($decimal, Decimal::value($decimal));
            ContractSchema::assert('BookList', [...$this->fixture('BookList'), 'aspektPriceCents' => $decimal]);
        }
        $this->assertSame(0, Decimal::integer('0'));
        $this->assertSame(-1, Decimal::integer('-1'));
    }

    public function test_record_capability_and_rich_dto_cannot_be_created_from_array_or_model(): void
    {
        $reflection = new ReflectionClass(ApprovedRecord::class);
        $this->assertTrue($reflection->isFinal());
        $this->assertTrue($reflection->getConstructor()->isPrivate());
        $this->assertTrue((new ReflectionClass(PageLanguageSelection::class))->getConstructor()->isPrivate());
        foreach ([BookDetail::class, RichValue::class] as $class) {
            try {
                new $class(['html' => '<script>unsafe()</script>', 'policy' => 'rcm1-'.str_repeat('0', 64)]);
                $this->fail('Forged contract accepted');
            } catch (\TypeError) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** @return array<string, mixed> */
    private function fixture(string $name): array
    {
        $value = [];
        foreach (ContractSchema::definitions()[$name] as $key => $type) {
            $nullable = str_starts_with($type, '?');
            $base = $nullable ? substr($type, 1) : $type;
            $value[$key] = match ($base) {
                'text' => '', 'id' => '9007199254740993', 'decimal' => '0', 'internal' => '/catalog/synthetic',
                'link' => 'https://example.test/synthetic', 'mediaUrl' => '/storage/files/synthetic.pdf',
                'language' => '', 'key' => 'synthetic', 'fingerprint' => 'rcm1-'.str_repeat('a', 64),
                'assetKind' => 'file', 'boolean' => false, 'integer' => -1, 'positive' => 1,
                'date' => '2024-02-29', 'time' => '23:59:59',
                default => str_ends_with($base, '[]') ? [] : $this->fixture($base),
            };
        }

        return $value;
    }

    /** @param array<string, mixed> $value */
    private function assertInvalid(string $name, array $value): void
    {
        try {
            ContractSchema::assert($name, $value);
            $this->fail('Invalid shape accepted: '.$name);
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }
}
