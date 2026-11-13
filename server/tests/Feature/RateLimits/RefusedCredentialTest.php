<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\RateLimits\SecurityEventKind;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Api\AddressFacts;
use App\Support\Api\RefusalResponse;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Http\Request;
use Tests\Support\StaticSettings;

/**
 * A refused credential is a counted refusal, and limited (docs/design.md SEC-7, SEC-28): each one is
 * counted against the caller's address, an IPv6 one by its /64, as a security event, and past the number
 * the setting gives the address is answered `overLimit` with the seconds to wait.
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

        $this->assertNull($limit->refusedCredential($this->requestFrom($prefix.'::1')));
        $this->assertNull($limit->refusedCredential($this->requestFrom($prefix.':ffff::2')));
        $refused = $limit->refusedCredential($this->requestFrom($prefix.'::3'));

        $this->assertInstanceOf(RefusalResponse::class, $refused);
        $this->assertSame(RefusalCode::OverLimit, $refused->refusal->code);
        $this->assertGreaterThan(0, (int) $refused->headers->get('Retry-After'));
        $this->assertSame([3], $this->counts($prefix.'::/64'));
        $this->assertNull($limit->refusedCredential($this->requestFrom($this->ownIpv6Prefix().'::1')));
    }

    public function test_bad_tokens_through_the_layer_are_refused_then_limited_with_one_event_row(): void
    {
        $address = $this->ownAddress();
        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        $bad = ['Authorization' => 'Bearer noSuchToken'];

        $this->callOperation('GET', '/api/v1/blockedAddresses', headers: $bad)->assertStatus(401);
        $this->callOperation('GET', '/api/v1/blockedAddresses', headers: $bad)->assertStatus(401);
        $refused = $this->callOperation('GET', '/api/v1/blockedAddresses', headers: $bad);

        $refused->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertGreaterThan(0, (int) $refused->headers->get('Retry-After'));
        $this->assertSame([3], $this->counts($address));
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);
        $this->callOperation('GET', '/api/v1/blockedAddresses', headers: $bad)->assertStatus(401);
    }

    /**
     * A request from an address, its connection read.
     *
     * @param  string  $address  The caller's address.
     */
    private function requestFrom(string $address): Request
    {
        $request = Request::create('/api/v1/anything');
        (new AddressFacts($address))->keepOn($request);

        return $request;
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
            ->where('kind', SecurityEventKind::BadCredential->value)->where('subject', $subject)->pluck('count');

        return array_values(array_map(static fn (mixed $count): int => (int) $count, $counts->all()));
    }
}
