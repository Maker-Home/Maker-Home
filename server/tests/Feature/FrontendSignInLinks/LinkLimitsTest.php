<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Enums\Catalogue\RateLimitClass;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\SignInPages\SignInPagesSettings;

/**
 * The numbers of links to one address, through a frontend (docs/design.md SEC-14, SEC-63, NTF-7, R240):
 * the minute's number for the address; the hour's, which the server's pages and the operation spend
 * together, with the one link an interval that is never refused; and a browser that signed in with the
 * address before, which is held to none of the address's numbers. Over a number the answer is
 * `overLimit` with `Retry-After`, and nothing is pushed.
 */
final class LinkLimitsTest extends FrontendSignInLinksTestCase
{
    public function test_the_minutes_number_for_an_address_holds_through_the_frontend(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 1);
        $address = $this->addressOf($this->people->withSignIn());

        $this->pass('linkRequests', ['address' => $address, 'type' => 'signIn'])->assertStatus(202);
        $refused = $this->pass('linkRequests', ['address' => $address, 'type' => 'passwordReset']);

        $refused->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertGreaterThan(0, (int) $refused->headers->get('Retry-After'));
        $this->assertSame(1, $this->waitingJobs());
    }

    public function test_the_page_and_the_operation_spend_one_hours_number_and_the_last_way_in_still_goes(): void
    {
        $this->settings->set(SignInPagesSettings::LINKS_TO_ADDRESS_PER_HOUR, 1);
        $address = $this->addressOf($this->people->withSignIn());
        $this->browse('POST', '/signIn/link', ['address' => $address]);

        $lastWay = $this->pass('linkRequests', ['address' => $address, 'type' => 'signIn']);
        $past = $this->pass('linkRequests', ['address' => $address, 'type' => 'signIn']);

        $lastWay->assertStatus(202);
        $past->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertNotNull($past->headers->get('Retry-After'));
        $this->assertSame(2, $this->waitingJobs(), 'The page\'s link and the last way in; the refused one pushed nothing.');
        $this->workQueue();
        $sent = $this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, $address);
        $this->assertCount(2, $sent);
        $this->assertStringStartsWith($this->frontend->origin.'/sign-in/link?secret=', (string) ($sent[1]->secrets['link'] ?? ''), 'The last way in lands on the frontend that asked.');
    }

    public function test_a_browser_that_signed_in_with_the_address_is_held_to_none_of_its_numbers(): void
    {
        $person = $this->people->withSignIn();
        $address = $this->addressOf($person);
        $known = $this->handleOf($this->press($this->opened($this->linkFor($address, 'signIn', SignInPagesNotices::SIGN_IN_LINK))));
        $this->settings->set(SignInPagesSettings::LINKS_TO_ADDRESS_PER_HOUR, 1);
        $this->pass('linkRequests', ['address' => $address, 'type' => 'signIn'])->assertStatus(202);
        $this->pass('linkRequests', ['address' => $address, 'type' => 'signIn'])->assertStatus(429);

        $this->pass('linkRequests', ['address' => $address, 'type' => 'passwordReset'], $known)->assertStatus(202);
        $this->pass('linkRequests', ['address' => $address, 'type' => 'signIn'], $known)->assertStatus(202);
    }
}
