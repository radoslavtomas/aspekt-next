<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\RichContentUrlFixtures;

final class RichContentUrlFixtureTest extends TestCase
{
    public function test_shared_generated_url_policy_fixtures_match_server_authority(): void
    {
        $path = dirname(__DIR__).'/Fixtures/rich-content-urls.json';
        $this->assertFileExists($path);
        $this->assertSame(RichContentUrlFixtures::encoded(), file_get_contents($path));
    }
}
