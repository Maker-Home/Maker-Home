<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Contracts\RateLimits\FailureLimit;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Api\RefusalResponse;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SettingDeclarations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RateLimits\LimiterStore;

/**
 * The failure limit as a call with no proven caller is counted against it, by its address in its class
 * (docs/design.md SEC-7, SEC-20, SEC-26, SEC-28): each refused credential is counted as a failure of the
 * class against the caller's address, an IPv6 one by its /64, and written as a security event, and past
 * the class's number the address is answered `overLimit` with the seconds to the minute's end. A call
 * nobody has proven yet is counted with no event, and taken back, never below nothing. The step that
 * identifies the caller counts its refused credentials the same way ({@see FailureLimitTest}).
 */
final class RefusedCredentialTest extends RateLimitsTestCase
{
    /** The class the counts are made in: the webhook door's, whose failures its operation counts. */
    private const RateLimitClass COUNTED_IN = RateLimitClass::IncomingNotification;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->useStaticSettings()->set(RateLimitSettings::failuresPerMinute(self::COUNTED_IN), 2);
        $this->travelTo(now()->startOfHour()->addMinutes(10)->addSeconds(5));
        $this->freezeTime();
    }

    public function test_refused_credentials_are_counted_by_the_64_and_limited_past_the_classs_number(): void
    {
        $limit = $this->app->make(FailureLimit::class);
        $prefix = $this->ownIpv6Prefix();

        $this->assertNull($limit->countRefusedCredential(self::COUNTED_IN, $prefix.'::1'));
        $this->assertNull($limit->countRefusedCredential(self::COUNTED_IN, $prefix.':ffff::2'));
        $refused = $limit->countRefusedCredential(self::COUNTED_IN, $prefix.'::3');

        $this->assertInstanceOf(RefusalResponse::class, $refused);
        $this->assertSame(RefusalCode::OverLimit, $refused->refusal->code);
        $this->assertSame('55', $refused->headers->get('Retry-After'), 'The wait is to the end of the minute.');
        $this->assertSame([3], $this->counts($prefix.'::/64'));
        $this->assertNull($limit->countRefusedCredential(self::COUNTED_IN, $this->ownIpv6Prefix().'::1'));
        $this->assertNull($limit->checkOverLimit(RateLimitClass::PublicReading, $prefix.'::1'), 'Another class keeps a count of its own.');
    }

    /**
     * The two stores a count may be kept in.
     *
     * @return array<string, array{string}>
     */
    public static function stores(): array
    {
        return ['the database store, as the server counts' => ['database'], 'a store no rollback reaches' => ['array']];
    }

    #[DataProvider('stores')]
    public function test_a_refusal_counted_inside_a_transaction_that_rolls_back_or_commits_is_counted_once_after_it(string $store): void
    {
        LimiterStore::use($this->app, $store);
        $limit = $this->app->make(FailureLimit::class);
        $address = $this->ownAddress();

        DB::beginTransaction();
        DB::beginTransaction();
        $this->assertNull($limit->countRefusedCredential(self::COUNTED_IN, $address));
        DB::rollBack();
        $this->assertSame([], $this->counts($address), 'Nothing is written while a transaction is open.');
        $this->assertNull($limit->countRefusedCredential(self::COUNTED_IN, $address));
        DB::rollBack();
        DB::transaction(fn (): ?RefusalResponse => $limit->countRefusedCredential(self::COUNTED_IN, $address));

        $this->assertSame([3], $this->counts($address));
        $this->assertInstanceOf(RefusalResponse::class, $limit->checkOverLimit(self::COUNTED_IN, $address), 'Three counted, past the two the setting allows, so the address is over.');
        $this->assertSame([3], $this->counts($address), 'Asking whether it is over writes nothing.');
        $this->assertNull($limit->checkOverLimit(self::COUNTED_IN, $this->ownAddress()));
    }

    #[DataProvider('stores')]
    public function test_an_unproven_call_is_counted_with_no_event_and_taken_back_never_below_nothing(string $store): void
    {
        LimiterStore::use($this->app, $store);
        $limit = $this->app->make(FailureLimit::class);
        $address = $this->ownAddress();

        DB::transaction(function () use ($limit, $address): void {
            $limit->countUnproven(self::COUNTED_IN, $address);
            $limit->countUnproven(self::COUNTED_IN, $address);
        });

        $refused = $limit->checkOverLimit(self::COUNTED_IN, $address);
        $this->assertInstanceOf(RefusalResponse::class, $refused, 'Two unproven calls reach the number.');
        $this->assertSame('55', $refused->headers->get('Retry-After'));
        $this->assertSame(0, $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)->where('subject', $address)->count(), 'An unproven call writes no security event.');

        $limit->decrementUnproven(self::COUNTED_IN, $address);
        $this->assertNull($limit->checkOverLimit(self::COUNTED_IN, $address), 'One taken back leaves the address below the number.');
        $limit->decrementUnproven(self::COUNTED_IN, $address);
        $limit->decrementUnproven(self::COUNTED_IN, $address);
        $limit->countUnproven(self::COUNTED_IN, $address);
        $this->assertNull($limit->checkOverLimit(self::COUNTED_IN, $address), 'A take back past nothing left the count at nothing.');
        $limit->countUnproven(self::COUNTED_IN, $address);
        $this->assertInstanceOf(RefusalResponse::class, $limit->checkOverLimit(self::COUNTED_IN, $address));

        $this->travel(1)->minutes();
        $this->assertNull($limit->checkOverLimit(self::COUNTED_IN, $address), 'The count ends with its minute.');
    }

    public function test_the_classs_own_number_is_ten_by_default_and_no_number_of_bad_credentials_is_declared(): void
    {
        $this->assertSame(10, RateLimitSettings::defaultFailuresPerMinute(self::COUNTED_IN));
        $this->assertNull($this->app->make(SettingDeclarations::class)->find('rateLimitBadCredentialPerMinute'));
    }

    /**
     * The counts of the bad-credential rows of a subject.
     *
     * @param  string  $subject  The subject.
     * @return list<int>
     */
    private function counts(string $subject): array
    {
        $counts = $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)
            ->where('type', SecurityEventType::BadCredential->value)->where('subject', $subject)->pluck('count');

        return array_values(array_map(static fn (mixed $count): int => (int) $count, $counts->all()));
    }
}
