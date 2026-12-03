<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\HookAnnouncer;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RateLimitClass;
use App\Models\People\Person;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SignIn\SignInSettings;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\SignInPages\SignInPagesSettings;

/**
 * The browser's session at the sign-in pages (docs/design.md SEC-18, SEC-19, SEC-20, SEC-59, SEC-63,
 * MSG-2, R91, R93): it lives as long as its setting and never less than a sign-in session's greatest
 * age, so a browser whose sign-in session a client keeps alive gives a reauthentication months later, and a
 * browser that signed in once is still known to its person's address after its sign-in session ended;
 * a browser not signed in to the session that asked a reauthentication is sent back to sign in again, and gives
 * nothing, as is any browser signed in as somebody else; giving a reauthentication gives the browser a new session
 * id; and a browser that signs in with an address for the first time announces a new device.
 */
final class PagesSessionTest extends SignInPagesTestCase
{
    public function test_the_pages_session_lives_its_setting_and_never_less_than_a_sign_in_sessions_greatest_age(): void
    {
        $this->assertSame(intdiv(315_360_000, 60), $this->app->make('config')->get('session.lifetime'), 'The greatest age, ten years, is the longer of the two to start with.');
        $this->settings->set(SignInPagesSettings::SIGN_IN_PAGES_SESSION_SECONDS, 3_600);
        $this->app->forgetInstance('session');

        $this->app->make('session');

        $this->assertSame(intdiv($this->settings->integer(SignInSettings::GREATEST_AGE_SECONDS) + 59, 60), $this->app->make('config')->get('session.lifetime'));
    }

    public function test_a_reauthentication_is_given_months_after_the_browser_last_opened_a_page_while_renewals_kept_its_sign_in_session_alive(): void
    {
        $signedIn = $this->browserSignedIn();
        foreach (range(1, 3) as $renewal) {
            $this->travel(20)->days();
            $this->app->make(SignInSessions::class)->touch($signedIn['session']);
        }
        $reauthenticationId = $this->reauthenticationAskedFor($this->browserToken($signedIn['session']));
        $before = $this->cookie;

        $given = $this->browse('POST', '/signIn/reauthentication/'.$reauthenticationId.'/password', ['password' => self::PASSWORD]);

        $this->assertStringEndsWith('/signedIn?state=state-of-the-sample-client', (string) $given->headers->get('Location'));
        $this->assertNotNull((new Reauthentication)->newQuery()->where('public_id', $reauthenticationId)->firstOrFail()->given_at);
        $this->assertNotNull($this->cookie);
        $this->assertNotSame($before, $this->cookie, 'Giving the reauthentication gives the browser a new session id.');
        $this->browse('GET', '/signIn/security')->assertStatus(200);
    }

    public function test_an_emailed_reauthentication_link_gives_the_browser_a_new_session_id_too(): void
    {
        $signedIn = $this->browserSignedIn();
        $reauthenticationId = $this->reauthenticationAskedFor($this->browserToken($signedIn['session']));
        $this->browse('POST', '/signIn/reauthentication/'.$reauthenticationId.'/link');
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::REAUTHENTICATION_LINK, $this->addressOf($signedIn['person'])));
        $before = $this->cookie;

        $given = $this->browse('POST', '/signIn/reauthenticationLink');

        $this->assertStringEndsWith('/signedIn?state=state-of-the-sample-client', (string) $given->headers->get('Location'));
        $this->assertNotSame($before, $this->cookie);
    }

    public function test_a_browser_that_signed_in_before_is_known_to_the_address_after_the_greatest_age_has_passed(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 1);
        // The pages' session is set to outlive a sign-in session's greatest age by two days, so the browser is
        // still known once that age has passed; the default is the greater of the two, and here they are equal.
        $this->settings->set(SignInPagesSettings::SIGN_IN_PAGES_SESSION_SECONDS, $this->settings->integer(SignInSettings::GREATEST_AGE_SECONDS) + 2 * 86_400);
        $this->app->forgetInstance('session');
        $this->app->make('session');
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $address = $this->addressOf($person);
        $this->signInWithPassword($address);
        $this->travel($this->settings->integer(SignInSettings::GREATEST_AGE_SECONDS) + 86_400)->seconds();
        [$own, $ownAddress] = [$this->cookie, $this->browserAddress];
        $this->cookie = null;
        $this->browserAddress = '2001:db8:25::1';
        $this->assertSame(303, $this->browse('POST', '/signIn/link', ['address' => $address])->getStatusCode());
        $this->assertSame(429, $this->browse('POST', '/signIn/link', ['address' => $address])->getStatusCode(), 'The address is over its limit.');

        [$this->cookie, $this->browserAddress] = [$own, $ownAddress];
        $asked = $this->browse('POST', '/signIn/link', ['address' => $address]);

        $this->assertSame(303, $asked->getStatusCode(), 'The browser that signed in as the person is not held to the limit.');
        $this->workQueue();
        $this->assertCount(2, $this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, $address));
    }

    public function test_a_browser_signed_in_to_another_session_of_the_same_person_is_sent_back_to_sign_in_and_gives_no_reauthentication(): void
    {
        $signedIn = $this->browserSignedIn();
        $reauthenticationId = $this->reauthenticationAskedFor($this->browserToken($signedIn['session']));
        $this->browse('POST', '/signIn/reauthentication/'.$reauthenticationId.'/link');
        $link = $this->linkSentTo(SignInPagesNotices::REAUTHENTICATION_LINK, $this->addressOf($signedIn['person']));
        $back = '/signedIn?'.http_build_query(['state' => 'state-of-the-sample-client', 'error' => 'signInNeeded']);

        $this->cookie = null;
        $this->signInWithPassword($this->addressOf($signedIn['person']));
        $this->assertCount(2, $this->openSessionsOf($signedIn['person']));
        $this->assertSame($back, $this->pathOf($this->browse('GET', '/signIn/reauthentication/'.$reauthenticationId)));
        $this->assertSame($back, $this->pathOf($this->browse('POST', '/signIn/reauthentication/'.$reauthenticationId.'/password', ['password' => self::PASSWORD])));
        $this->browse('GET', $link);
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/reauthenticationLink')));

        $this->assertNull((new Reauthentication)->newQuery()->where('public_id', $reauthenticationId)->firstOrFail()->given_at);
    }

    public function test_a_browser_signed_in_as_another_person_gives_no_reauthentication_by_password_or_by_the_emailed_link(): void
    {
        $signedIn = $this->browserSignedIn();
        $reauthenticationId = $this->reauthenticationAskedFor($this->browserToken($signedIn['session']));
        $this->browse('POST', '/signIn/reauthentication/'.$reauthenticationId.'/link');
        $link = $this->linkSentTo(SignInPagesNotices::REAUTHENTICATION_LINK, $this->addressOf($signedIn['person']));

        $this->cookie = null;
        $other = $this->people->withSignIn();
        $this->givePassword($other);
        $this->signInWithPassword($this->addressOf($other));
        $this->assertStringContainsString('error=signInNeeded', $this->pathOf($this->browse('POST', '/signIn/reauthentication/'.$reauthenticationId.'/password', ['password' => self::PASSWORD])));
        $this->browse('GET', $link);
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/reauthenticationLink')));

        $this->assertNull((new Reauthentication)->newQuery()->where('public_id', $reauthenticationId)->firstOrFail()->given_at);
    }

    public function test_a_browser_signing_in_with_an_address_for_the_first_time_announces_a_new_device_and_only_then(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $address = $this->addressOf($person);

        $this->signInWithPassword($address);
        $this->browse('POST', '/signIn/signOut');
        $this->signInWithPassword($address);
        $this->assertSame(1, $this->newDevicesOf($person), 'The same browser signing in again is not a new device.');

        $this->cookie = null;
        $this->signInWithPassword($address);
        $this->assertSame(2, $this->newDevicesOf($person));
    }

    public function test_a_sign_in_whose_new_device_cannot_be_announced_starts_no_session(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->app->instance(HookAnnouncer::class, new class implements HookAnnouncer
        {
            /**
             * Fail to announce a new device.
             *
             * @param  HookName  $hook  What happened.
             * @param  array<string, string|int|bool|null>  $about  What it is about.
             * @param  list<string>  $changedFields  The fields that changed.
             *
             * @throws \RuntimeException For a new device.
             */
            #[\Override]
            public function announce(HookName $hook, array $about, array $changedFields = []): void
            {
                if ($hook === HookName::SignInNewDevice) {
                    throw new \RuntimeException('The outbox could not be written.');
                }
            }
        });

        $this->signInWithPassword($this->addressOf($person));

        $this->assertSame(0, (new SignInSession)->newQuery()->where('person_id', $person->id)->count(), 'The session and its announcement are one change.');
    }

    /**
     * How many times a sign-in from a new device was announced for a person.
     *
     * @param  Person  $person  The person.
     */
    private function newDevicesOf(Person $person): int
    {
        return count(array_filter($this->hooks->announced, static fn (array $announced): bool => $announced[0] === HookName::SignInNewDevice && $announced[1] === ['personId' => $person->public_id]));
    }
}
