<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Enums\RateLimits\SecurityEventKind;
use App\Support\SignInPages\KeyAttemptSettings;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Facades\DB;
use Tests\Support\FirstParty\MarkedFrontend;

/**
 * The key's own number of link requests an hour, through the operation (docs/design.md SEC-28, SEC-63):
 * past it a browser not known to the address typed is refused `overLimit` with `Retry-After`, with a
 * security event of its own kind against the key and an error line, and nothing is pushed; a browser that
 * signed in with the address goes on; another key has a number of its own.
 */
final class KeyLimitsTest extends FrontendSignInLinksTestCase
{
    public function test_past_its_link_requests_a_key_is_refused_and_a_browser_known_to_the_address_goes_on(): void
    {
        $person = $this->people->withSignIn();
        $address = $this->addressOf($person);
        $known = $this->handleOf($this->press($this->opened($this->linkFor($address, 'signIn', SignInPagesNotices::SIGN_IN_LINK))));
        $this->settings->set(KeyAttemptSettings::LINK_REQUESTS_PER_HOUR, 1);
        $jobs = $this->waitingJobs();

        $refused = $this->pass('linkRequests', ['address' => 'someone-'.bin2hex(random_bytes(4)).'@example.org', 'kind' => 'passwordReset']);
        $knownAsks = $this->pass('linkRequests', ['address' => $address, 'kind' => 'signIn'], $known);
        $other = $this->frontend;
        $this->frontend = $this->frontends->make();
        $otherKeyAsks = $this->pass('linkRequests', ['address' => $address, 'kind' => 'signIn']);

        $refused->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertGreaterThan(0, (int) $refused->headers->get('Retry-After'));
        $knownAsks->assertStatus(202);
        $otherKeyAsks->assertStatus(202);
        $this->assertSame($jobs + 2, $this->waitingJobs(), 'The refused ask pushed nothing.');
        $this->assertSame(1, $this->eventsAbout($other));
        $this->assertNotSame([], $this->log->messages('error'));
    }

    /**
     * How many link requests past its number a frontend's key was counted for.
     *
     * @param  MarkedFrontend  $frontend  The frontend.
     */
    private function eventsAbout(MarkedFrontend $frontend): int
    {
        return (int) DB::table('security_events')->where('kind', SecurityEventKind::KeyLinkRequestsOverLimit->value)->where('subject', $frontend->key->public_id)->sum('count');
    }
}
