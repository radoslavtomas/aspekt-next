<?php

namespace Tests\Unit;

use App\Data\ShellProps;
use App\Enums\Locale;
use PHPUnit\Framework\TestCase;

class ShellPropsTest extends TestCase
{
    public function test_locale_contract_is_explicit_and_translations_have_the_same_keys(): void
    {
        $sk = (new ShellProps(Locale::Slovak))->toArray();
        $en = (new ShellProps(Locale::English))->toArray();
        $this->assertSame(['locale', 'shell'], array_keys($sk));
        $this->assertSame(array_keys($sk['shell']), array_keys($en['shell']));
        $this->assertNull(Locale::tryFrom('de'));
        $this->assertSame('sk', $sk['locale']);
        $this->assertSame('en', $en['locale']);
    }
}
