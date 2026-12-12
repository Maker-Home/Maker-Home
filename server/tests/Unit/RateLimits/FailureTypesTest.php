<?php

declare(strict_types=1);

namespace Tests\Unit\RateLimits;

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\RefusalType;
use App\Support\Api\NoFailureLimit;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * What fails (docs/design.md SEC-7): every refusal a caller's own call brings about, never one over a
 * limit or one of the server's state; the webhook door's class alone leaves its failures to its
 * operation; and the stand-in counts nothing.
 */
final class FailureTypesTest extends TestCase
{
    public function test_a_refusal_fails_by_its_type_alone(): void
    {
        $failing = array_values(array_map(static fn (RefusalType $type): string => $type->value, array_filter(RefusalType::cases(), static fn (RefusalType $type): bool => $type->isFailure())));

        $this->assertSame(['invalidArgument', 'noCredential', 'forbidden', 'notFound', 'conflict', 'rule', 'tooLarge'], $failing);
    }

    public function test_only_the_webhook_doors_class_leaves_its_failures_to_its_operation(): void
    {
        $left = array_values(array_filter(RateLimitClass::cases(), static fn (RateLimitClass $class): bool => $class->countsFailuresInItsOperation()));

        $this->assertSame([RateLimitClass::IncomingNotification], $left);
    }

    public function test_the_stand_in_counts_nothing_and_leaves_a_refused_credentials_own_refusal(): void
    {
        $none = new NoFailureLimit;

        $none->countFailure(RateLimitClass::SignIn, Request::create('/api/v1/anything'));
        $this->assertNull($none->countRefusedCredential(RateLimitClass::SignIn, '198.51.100.1'));
    }
}
