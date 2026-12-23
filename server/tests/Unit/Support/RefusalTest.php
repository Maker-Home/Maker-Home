<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\RefusalType;
use App\Enums\Registrations\CredentialNotAcceptedReason;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * A refusal carries its code as the API writes it, its type from the code, and the fields only its own code
 * carries (API-3).
 */
final class RefusalTest extends TestCase
{
    public function test_a_refusal_carries_its_code_as_the_api_writes_it(): void
    {
        $refused = new Refusal(RefusalCode::InvalidArgument, 'For the person.', 'For the developer.', ['personId' => 'Not an id.']);

        $this->assertSame('invalidArgument', $refused->codeText());
        $this->assertSame('For the person.', $refused->message);
        $this->assertSame('For the developer.', $refused->devMessage);
        $this->assertSame(['personId' => 'Not an id.'], $refused->fields);
    }

    public function test_the_type_comes_from_the_code(): void
    {
        $refused = new Refusal(RefusalCode::InvalidArgument, 'm', 'd');

        $this->assertSame(RefusalType::InvalidArgument, $refused->type());
        $this->assertSame([], $refused->fields);
    }

    public function test_a_refusal_that_a_person_is_not_registered_and_no_other_says_whether_a_seat_is_free(): void
    {
        $this->assertTrue((new Refusal(RefusalCode::NotRegistered, 'm', 'd', seatFree: true))->seatFree);
        $this->assertThrows(static fn (): Refusal => new Refusal(RefusalCode::NotRegistered, 'm', 'd'), \InvalidArgumentException::class);
        $this->assertThrows(static fn (): Refusal => new Refusal(RefusalCode::RegistrationNotValid, 'm', 'd', seatFree: false), \InvalidArgumentException::class);
    }

    public function test_a_refusal_that_a_scanned_code_is_not_taken_and_no_other_says_why(): void
    {
        $this->assertSame(CredentialNotAcceptedReason::BadgeExpired, (new Refusal(RefusalCode::CredentialNotAccepted, 'm', 'd', reason: CredentialNotAcceptedReason::BadgeExpired))->reason);
        $this->assertThrows(static fn (): Refusal => new Refusal(RefusalCode::CredentialNotAccepted, 'm', 'd'), \InvalidArgumentException::class);
        $this->assertThrows(static fn (): Refusal => new Refusal(RefusalCode::NotRegistered, 'm', 'd', seatFree: true, reason: CredentialNotAcceptedReason::CredentialUnknown), \InvalidArgumentException::class);
    }

    public function test_a_refusal_that_the_price_is_not_the_one_shown_and_no_other_carries_the_total(): void
    {
        $this->assertSame(4000, (new Refusal(RefusalCode::PriceChanged, 'm', 'd', total: new Money(4000, 'USD')))->total?->amount);
        $this->assertThrows(static fn (): Refusal => new Refusal(RefusalCode::PriceChanged, 'm', 'd'), \InvalidArgumentException::class);
        $this->assertThrows(static fn (): Refusal => new Refusal(RefusalCode::InvalidArgument, 'm', 'd', total: new Money(0, 'USD')), \InvalidArgumentException::class);
    }

    public function test_only_a_refusal_that_a_person_is_blocked_carries_when_the_block_ends(): void
    {
        $ends = new \DateTimeImmutable('@0');
        $this->assertSame($ends, (new Refusal(RefusalCode::RegistrationBlocked, 'm', 'd', blockedUntil: $ends))->blockedUntil);
        $this->assertNull((new Refusal(RefusalCode::RegistrationBlocked, 'm', 'd'))->blockedUntil);
        $this->assertThrows(static fn (): Refusal => new Refusal(RefusalCode::InvalidArgument, 'm', 'd', blockedUntil: $ends), \InvalidArgumentException::class);
    }

    public function test_a_refusal_that_an_event_is_begun_too_early_and_no_other_carries_when_it_is_taken(): void
    {
        $opens = new \DateTimeImmutable('@0');
        $this->assertSame($opens, (new Refusal(RefusalCode::TooEarly, 'm', 'd', opensAt: $opens))->opensAt);
        $this->assertThrows(static fn (): Refusal => new Refusal(RefusalCode::TooEarly, 'm', 'd'), \InvalidArgumentException::class);
        $this->assertThrows(static fn (): Refusal => new Refusal(RefusalCode::InvalidArgument, 'm', 'd', opensAt: $opens), \InvalidArgumentException::class);
    }

    public function test_every_core_code_is_lower_camel_case(): void
    {
        foreach (RefusalCode::cases() as $case) {
            $this->assertMatchesRegularExpression('/^[a-z][A-Za-z0-9]*$/', $case->value);
        }
    }

    /**
     * Assert that some work throws.
     *
     * @param  \Closure(): mixed  $work  The work.
     * @param  class-string<\Throwable>  $class  What it throws.
     */
    private function assertThrows(\Closure $work, string $class): void
    {
        try {
            $work();
        } catch (\Throwable $thrown) {
            $this->assertInstanceOf($class, $thrown);

            return;
        }
        $this->fail("Nothing was thrown, where {$class} was expected.");
    }
}
