<?php

declare(strict_types=1);

namespace Tests\Feature\SignInFlows;

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Services\SignInPages\AddressFingerprints;
use App\Services\SignInPages\LinkAddressLimits;
use App\Services\SignInPages\SignInLinkLimits;
use App\Support\Api\RefusalResponse;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Support\Facades\DB;

/**
 * The counts by target of a link, apart from its source (docs/design.md SEC-7, SEC-14, SEC-63, R240):
 * for an operation, whose source the API layer counted, the minute's number for the address typed and
 * for a signed-in browser's own session are counted here, under the keys the pages count them by.
 */
final class SignInLinkLimitsTest extends SignInFlowsTestCase
{
    public function test_without_a_source_the_minutes_number_for_an_address_is_counted_and_named_by_its_fingerprint(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 1);
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 1);
        $address = 'someone-'.bin2hex(random_bytes(4)).'@example.org';
        $limits = $this->app->make(SignInLinkLimits::class);

        $first = $limits->byTarget($this->flowRequest(self::newKey()), $address);
        $this->cookie = null;
        $second = $limits->byTarget($this->flowRequest(self::newKey()), $address);

        $this->assertNull($first, 'No count by source is made here, so one call under a source\'s number of one goes.');
        $this->assertInstanceOf(RefusalResponse::class, $second);
        $this->assertSame(RefusalCode::OverLimit, $second->refusal->code);
        $subject = LinkAddressLimits::EVENT_SUBJECT.$this->app->make(AddressFingerprints::class)->of($address);
        $this->assertTrue(DB::table('security_events')->where('subject', $subject)->exists());
    }

    public function test_the_pages_and_an_operation_spend_one_minutes_number_for_an_address(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 1);
        $address = 'someone-'.bin2hex(random_bytes(4)).'@example.org';
        $this->browse('POST', '/signIn/link', ['address' => $address]);

        $this->cookie = null;
        $refused = $this->app->make(SignInLinkLimits::class)->byTarget($this->flowRequest(self::newKey()), $address);

        $this->assertInstanceOf(RefusalResponse::class, $refused);
    }

    public function test_a_signed_in_browsers_own_session_has_a_minutes_number(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 1);
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $request = $this->flowRequest();
        $this->flows()->byPassword($request, $this->addressOf($person), self::PASSWORD, null);
        $this->finish($request);
        $session = $this->openSessionsOf($person)[0];
        $limits = $this->app->make(SignInLinkLimits::class);

        $first = $limits->byOwnSession($this->flowRequest(), $session, $this->addressOf($person));
        $second = $limits->byOwnSession($this->flowRequest(), $session, $this->addressOf($person));

        $this->assertNull($first);
        $this->assertInstanceOf(RefusalResponse::class, $second);
        $this->assertSame(RefusalCode::OverLimit, $second->refusal->code);
    }
}
