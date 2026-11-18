<?php

declare(strict_types=1);

namespace Tests\Unit\Registrations;

use App\Enums\Access\AccessReason;
use App\Enums\Registrations\CredentialNotAcceptedReason;
use PHPUnit\Framework\TestCase;

/**
 * Why a code scanned at a check-in is not taken (docs/design.md POR-12, ACC-5): each reason of a credential
 * the scan gives has its own, and a reason that is not one of a credential is a fault.
 */
final class CredentialNotAcceptedReasonTest extends TestCase
{
    public function test_each_reason_of_a_credential_has_its_own(): void
    {
        $this->assertSame(CredentialNotAcceptedReason::BadgeExpired, CredentialNotAcceptedReason::of(AccessReason::BadgeExpired));
        $this->assertSame(CredentialNotAcceptedReason::BadgeReplayed, CredentialNotAcceptedReason::of(AccessReason::BadgeReplayed));
        $this->assertSame(CredentialNotAcceptedReason::EnrollmentRevoked, CredentialNotAcceptedReason::of(AccessReason::EnrollmentRevoked));
    }

    public function test_a_reason_that_is_not_one_of_a_credential_is_a_fault(): void
    {
        foreach (AccessReason::cases() as $reason) {
            if (in_array($reason, [AccessReason::BadgeExpired, AccessReason::BadgeReplayed, AccessReason::EnrollmentRevoked], true)) {
                continue;
            }
            try {
                CredentialNotAcceptedReason::of($reason);
                $this->fail("{$reason->value} is taken as a reason of a credential.");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
