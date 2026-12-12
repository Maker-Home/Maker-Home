<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\RateLimits\SourceLimiter;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\RateLimits\RateLimitTarget;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Http\Request;
use Tests\Support\StaticSettings;

/**
 * The limit by target (docs/design.md SEC-7): a caller who moves from address to address is still
 * refused once the target they aim at is over its number, the refusal is counted against the target,
 * and the address that was refused is not counted for it. An address a member typed has one count for
 * every class that mails it (SEC-14).
 */
final class TargetLimitTest extends RateLimitsTestCase
{
    private StaticSettings $settings;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = $this->useStaticSettings();
    }

    public function test_a_target_over_its_number_is_refused_from_a_fresh_address_and_counted_by_target(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 2);
        $target = new RateLimitTarget('signInLink:'.$this->ids->next()->value);
        $limiter = $this->app->make(SourceLimiter::class);

        $first = $limiter->limit(RateLimitClass::SignIn, $this->requestFrom($this->ownAddress(), $target));
        $second = $limiter->limit(RateLimitClass::SignIn, $this->requestFrom($this->ownAddress(), $target));
        $this->assertInstanceOf(Unlimited::class, $first);
        $this->assertInstanceOf(Unlimited::class, $second);
        $fresh = $this->ownAddress();
        $refused = $limiter->limit(RateLimitClass::SignIn, $this->requestFrom($fresh, $target));

        $this->assertInstanceOf(RefusalResponse::class, $refused);
        $this->assertSame(RefusalCode::OverLimit, $refused->refusal->code);
        $wait = (int) $refused->headers->get('Retry-After');
        $this->assertGreaterThan(0, $wait);
        $this->assertLessThanOrEqual(60, $wait);
        $rows = $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)
            ->where('type', SecurityEventType::OverLimit->value)->where('subject', $target->subject)->get();
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertNotNull($row);
        $this->assertSame('target', $row->counted_by);
        $this->assertSame('signIn', $row->rate_limit_class);

        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 1);
        $this->assertInstanceOf(Unlimited::class, $limiter->limit(RateLimitClass::SignIn, $this->requestFrom($fresh)), 'The refused address was not counted.');
    }

    public function test_every_class_that_mails_one_typed_address_adds_to_one_count(): void
    {
        $this->settings->set(RateLimitSettings::TYPED_ADDRESS_PER_TARGET, 2);
        $fingerprints = $this->app->make(AddressFingerprints::class);
        $address = 'typed'.$this->ids->next()->value.'@example.org';
        $limiter = $this->app->make(SourceLimiter::class);
        $member = new Caller(CredentialType::Token, $this->ids->next(), $this->ids->next(), [TokenScope::Everything]);
        $admin = new Caller(CredentialType::Token, $this->ids->next(), $this->ids->next(), [TokenScope::Everything]);

        $first = $limiter->limit(RateLimitClass::SignedInMember, $this->requestBy($member, RateLimitTarget::typedAddress($address, $fingerprints)));
        $second = $limiter->limit(RateLimitClass::Admin, $this->requestBy($admin, RateLimitTarget::typedAddress(strtoupper($address), $fingerprints)));
        $third = $limiter->limit(RateLimitClass::SignedInMember, $this->requestBy($member, RateLimitTarget::typedAddress($address, $fingerprints)));

        $this->assertInstanceOf(Unlimited::class, $first);
        $this->assertInstanceOf(Unlimited::class, $second);
        $this->assertInstanceOf(RefusalResponse::class, $third, 'The member\'s second message is the address\'s third: the admin\'s counted too.');
        $this->assertSame(RefusalCode::OverLimit, $third->refusal->code);
    }

    /**
     * A call by a person's token from an address of the test's own, aimed at a target.
     *
     * @param  Caller  $caller  The caller.
     * @param  RateLimitTarget  $target  The target.
     */
    private function requestBy(Caller $caller, RateLimitTarget $target): Request
    {
        $request = Request::create('/api/v1/anything', 'POST');
        (new AddressDetails($this->ownAddress()))->keepOn($request);
        $caller->keepOn($request);
        $target->keepOn($request);

        return $request;
    }

    /**
     * A call from an address with no credential, aimed at a target when one is given.
     *
     * @param  string  $address  The caller's address.
     * @param  ?RateLimitTarget  $target  The target.
     */
    private function requestFrom(string $address, ?RateLimitTarget $target = null): Request
    {
        $request = Request::create('/signIn', 'POST');
        (new AddressDetails($address))->keepOn($request);
        Caller::nobody()->keepOn($request);
        $target?->keepOn($request);

        return $request;
    }
}
