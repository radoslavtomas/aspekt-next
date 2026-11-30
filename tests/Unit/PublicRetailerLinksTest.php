<?php

namespace Tests\Unit;

use App\Support\PublicContent\RetailerLinks;
use App\Support\RichContent\ContentPolicy;
use PHPUnit\Framework\TestCase;

final class PublicRetailerLinksTest extends TestCase
{
    public function test_single_decode_strict_shape_order_and_invalid_item_omission(): void
    {
        $stored = json_encode([
            ['eshop_name' => 'First', 'link' => 'https://example.test/a', 'private' => 'not transported'],
            ['eshop_name' => 'Unsafe', 'link' => 'javascript:alert(1)'],
            ['eshop_name' => 'Storage', 'link' => '/%73torage/a.pdf'],
            ['eshop_name' => '', 'link' => 'https://example.test/a'],
            ['label' => 'Wrong keys', 'url' => 'https://example.test/a'],
            ['eshop_name' => 123, 'link' => 'https://example.test/a'],
            ['eshop_name' => 'Second', 'link' => '/approved-page'],
        ], JSON_THROW_ON_ERROR);
        $result = RetailerLinks::fromStored($stored, new ContentPolicy);
        $this->assertSame([
            ['label' => 'First', 'url' => 'https://example.test/a', 'external' => true],
            ['label' => 'Second', 'url' => '/approved-page', 'external' => false],
        ], array_map(fn ($link): array => $link->toArray(), $result->links()));
        $this->assertSame(5, $result->rejectedCount());
        $this->assertSame('{}', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function test_malformed_double_encoded_overbound_or_nonlist_json_is_not_repaired(): void
    {
        foreach ([null, '', '{broken', '{}', '"[]"', '[[["no"]]]', '[{"eshop_name":1.5,"link":"/a"}]', str_repeat('a', 65537), json_encode(array_fill(0, RetailerLinks::MAX_LINKS + 1, ['eshop_name' => 'Synthetic', 'link' => '/page']), JSON_THROW_ON_ERROR)] as $value) {
            $this->assertSame([], RetailerLinks::fromStored($value, new ContentPolicy)->links());
        }
    }
}
