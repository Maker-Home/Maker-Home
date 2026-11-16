<?php

declare(strict_types=1);

namespace Tests\Unit\Audit;

use App\Enums\AuditClass;
use App\Support\Audit\AuditValue;
use PHPUnit\Framework\TestCase;

/**
 * A stored value becomes a JSON scalar the fingerprint reads the same way every time.
 */
final class AuditValueTest extends TestCase
{
    public function test_each_type_of_stored_value_has_its_form(): void
    {
        $this->assertNull(AuditValue::of(null));
        $this->assertSame(3, AuditValue::of(3));
        $this->assertTrue(AuditValue::of(true));
        $this->assertSame('0.1', AuditValue::of(0.1));
        $this->assertSame('text', AuditValue::of('text'));
        $moment = (new \DateTimeImmutable)->setTimezone(new \DateTimeZone('+02:00'));
        $this->assertSame($moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.u\\Z'), AuditValue::of($moment));
        $this->assertStringEndsWith('Z', (string) AuditValue::of($moment));
        $this->assertSame('secret', AuditValue::of(AuditClass::Secret));
        $this->assertSame('base64:/w==', AuditValue::of("\xff"));
    }

    public function test_a_value_with_no_stored_form_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AuditValue::of(['a' => 1]);
    }
}
