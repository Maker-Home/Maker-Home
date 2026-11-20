<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Api\RefusalResponse;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RateLimits\LimiterStore;
use Tests\Support\StaticSettings;

/**
 * The bad-credential limit, as its callers other than the step that identifies the caller count it
 * (docs/design.md SEC-7, SEC-28): each refused credential is counted against the caller's address, an
 * IPv6 one by its /64, as a security event, and past the number the setting gives the address is answered
 * `overLimit` with the seconds to wait. The step counts a refused credential as a failure of its route's
 * class ({@see FailureLimitTest}).
 */
final class RefusedCredentialTest extends RateLimitsTestCase
{
    private StaticSettings $settings;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = $this->useStaticSettings();
        $this->settings->set(RateLimitSettings::BAD_CREDENTIAL_PER_MINUTE, 2);
        $this->travelTo(now()->startOfHour()->addMinutes(10));
    }

    public function test_refused_credentials_are_counted_by_the_64_and_limited_past_the_setting(): void
    {
        $limit = $this->app->make(RefusedCredentialLimit::class);
        $prefix = $this->ownIpv6Prefix();

        $this->assertNull($limit->refusedCredential($prefix.'::1'));
        $this->assertNull($limit->refusedCredential($prefix.':ffff::2'));
        $refused = $limit->refusedCredential($prefix.'::3');

        $this->assertInstanceOf(RefusalResponse::class, $refused);
        $this->assertSame(RefusalCode::OverLimit, $refused->refusal->code);
        $this->assertGreaterThan(0, (int) $refused->headers->get('Retry-After'));
        $this->assertSame([3], $this->counts($prefix.'::/64'));
        $this->assertNull($limit->refusedCredential($this->ownIpv6Prefix().'::1'));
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
        $limit = $this->app->make(RefusedCredentialLimit::class);
        $address = $this->ownAddress();

        DB::beginTransaction();
        DB::beginTransaction();
        $this->assertNull($limit->refusedCredential($address));
        DB::rollBack();
        $this->assertSame([], $this->counts($address), 'Nothing is written while a transaction is open.');
        $this->assertNull($limit->refusedCredential($address));
        DB::rollBack();
        DB::transaction(fn (): ?RefusalResponse => $limit->refusedCredential($address));

        $this->assertSame([3], $this->counts($address));
        $this->assertInstanceOf(RefusalResponse::class, $limit->overLimit($address), 'Three counted, past the two the setting allows.');
        $this->assertSame([3], $this->counts($address), 'Asking whether it is over counts nothing.');
        $this->assertNull($limit->overLimit($this->ownAddress()));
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
