<?php

declare(strict_types=1);

namespace Tests\Unit\Recovery;

use App\Support\Recovery\RecoveryRetryKeys;
use PHPUnit\Framework\TestCase;

/**
 * The origin keys of a case's retries (docs/design.md PAY-16, PAY-21): each begins with the part's word,
 * names its case and what it is for, so two retries for one thing are one key, and a key gives back its
 * case.
 */
final class RecoveryRetryKeysTest extends TestCase
{
    /** A case's public id. */
    private const string CASE_ID = 'Kq7mZx2NvR9tLb4WpY8sHd';

    public function test_each_retry_has_a_key_of_its_own_that_names_its_case(): void
    {
        $keys = [
            RecoveryRetryKeys::onDay(self::CASE_ID, 3),
            RecoveryRetryKeys::onDay(self::CASE_ID, 7),
            RecoveryRetryKeys::onSavedMethod(self::CASE_ID, 'M3thodSaved00000000000'),
            RecoveryRetryKeys::byHand(self::CASE_ID, null),
            RecoveryRetryKeys::byHand(self::CASE_ID, 'Ch4rgeLast000000000000'),
        ];

        $this->assertSame($keys, array_values(array_unique($keys)));
        foreach ($keys as $key) {
            $this->assertStringStartsWith('recoveryRetry:', $key);
            $this->assertSame(self::CASE_ID, RecoveryRetryKeys::caseOf($key));
        }
        $this->assertSame(RecoveryRetryKeys::onDay(self::CASE_ID, 3), RecoveryRetryKeys::onDay(self::CASE_ID, 3));
    }

    public function test_a_key_of_another_part_names_no_case(): void
    {
        $this->assertNull(RecoveryRetryKeys::caseOf('renewal:'.self::CASE_ID.':2026'));
        $this->assertNull(RecoveryRetryKeys::caseOf(null));
    }
}
