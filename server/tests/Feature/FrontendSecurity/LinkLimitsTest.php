<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecurity;

use App\Enums\Catalogue\RateLimitClass;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Str;

/**
 * The numbers of links to one address, on the frontend's change of sign-in address (docs/design.md SEC-7,
 * SEC-14, SEC-63, R240): the link that asks a new address to confirm is counted by that address, as the
 * server's security page counts it, so nobody floods one inbox by asking from many signed-in browsers.
 * Past the number the answer is `overLimit` with the seconds to wait, nothing is sent, and the reauthentication the
 * call carried is left to be used.
 */
final class LinkLimitsTest extends FrontendSecurityTestCase
{
    public function test_past_the_minutes_number_for_the_new_address_the_ask_is_over_the_limit_and_sends_nothing(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 1);
        $target = 'flooded-'.Str::lower(Str::random(10)).'@example.org';
        $first = $this->throughFrontend();
        $second = $this->throughFrontend();
        $this->proven($first['session'], 'requestOwnSignInAddressChange', $first['person']);
        $this->proven($second['session'], 'requestOwnSignInAddressChange', $second['person']);

        $asked = $this->callOperation('POST', $this->pathOf($first['person'], 'ownSignInAddressChanges'), ['address' => $target], $first['headers']);
        $refused = $this->callOperation('POST', $this->pathOf($second['person'], 'ownSignInAddressChanges'), ['address' => $target], $second['headers']);
        $this->workQueue();
        $sentInTheMinute = count($this->notifier->to(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $target));
        $this->travel(61)->seconds();
        $later = $this->callOperation('POST', $this->pathOf($second['person'], 'ownSignInAddressChanges'), ['address' => $target], $second['headers']);
        $this->workQueue();

        $asked->assertStatus(202);
        $refused->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertGreaterThan(0, (int) $refused->headers->get('Retry-After'));
        $this->assertSame(1, $sentInTheMinute, 'Only the first link of the minute went to the address.');
        $later->assertStatus(202);
        $this->assertCount(2, $this->notifier->to(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $target), 'The reauthentication the refused call carried was used by the next.');
    }
}
