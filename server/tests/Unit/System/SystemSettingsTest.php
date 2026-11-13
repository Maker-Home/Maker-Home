<?php

declare(strict_types=1);

namespace Tests\Unit\System;

use App\Support\System\SystemSettings;
use PHPUnit\Framework\TestCase;

/**
 * The system part's settings (docs/design.md OPS-9, LOG-4, LOG-6): neutral defaults, each of which its
 * own check passes, and a check that refuses what the setting cannot hold.
 */
final class SystemSettingsTest extends TestCase
{
    public function test_every_default_passes_its_own_check(): void
    {
        $checks = SystemSettings::checks();
        foreach (SystemSettings::declarations() as $declaration) {
            $this->assertArrayHasKey($declaration->name, $checks);
            $this->assertNull($checks[$declaration->name]($declaration->default), $declaration->name);
        }
    }

    public function test_each_check_refuses_what_its_setting_cannot_hold(): void
    {
        $checks = SystemSettings::checks();

        $this->assertNotNull($checks[SystemSettings::ORGANIZATION_NAME]('  '));
        $this->assertNotNull($checks[SystemSettings::ORGANIZATION_TIME_ZONE]('Middle/Nowhere'));
        $this->assertNull($checks[SystemSettings::ORGANIZATION_TIME_ZONE]('America/New_York'));
        $this->assertNotNull($checks[SystemSettings::ORGANIZATION_CURRENCY]('usd'));
        $this->assertNull($checks[SystemSettings::ORGANIZATION_CURRENCY]('EUR'));
        $this->assertNotNull($checks[SystemSettings::STORED_LOG_LEVEL]('notice'));
        $this->assertNotNull($checks[SystemSettings::STORED_LOG_KEEP_DAYS](0));
    }
}
