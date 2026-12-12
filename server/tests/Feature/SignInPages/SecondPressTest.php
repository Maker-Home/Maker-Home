<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\SignIn\ReauthenticationRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\SignInAddressChange;
use App\Models\SignIn\Reauthentication;
use App\Models\SignInPages\SignInLink;
use App\Services\SignInPages\KnownBrowsers;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInLinks;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A link pressed twice (docs/design.md SEC-20, R96): a second press from the same browser within a few
 * seconds, whether it arrives with the browser session the first press came with (the two interleaved)
 * or with the one the first press gave (the two in turn), is answered as the first was and does nothing
 * again: a sign-in keeps the browser signed in to the session the first press started, a reauthentication's link
 * goes back to the client, a confirmation says it is done. From another browser session, or later, a
 * used link does not work.
 */
final class SecondPressTest extends SignInPagesTestCase
{
    public function test_a_sign_in_link_pressed_twice_keeps_the_browser_signed_in_to_the_one_session_it_started(): void
    {
        $person = $this->people->withSignIn();
        $this->browse('POST', '/signIn/link', ['address' => $this->addressOf($person)]);
        $this->workQueue();
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SIGN_IN_LINK, $this->addressOf($person)));
        $opened = $this->cookie;

        $first = $this->browse('POST', '/signIn/emailedLink');
        $this->cookie = $opened;
        $interleaved = $this->browse('POST', '/signIn/emailedLink');
        $this->browse('GET', '/signIn/security')->assertStatus(200);
        $inTurn = $this->browse('POST', '/signIn/emailedLink');
        $this->browse('GET', '/signIn/security')->assertStatus(200);

        $this->assertSame('/signIn/security', $this->pathOf($first));
        $this->assertSame('/signIn/security', $this->pathOf($interleaved), 'The press that crossed the first is answered as it was.');
        $this->assertSame('/signIn/security', $this->pathOf($inTurn), 'A press after the first is answered as it was.');
        $this->assertCount(1, $this->openSessionsOf($person), 'One session was started, and the browser holds it.');

        $this->cookie = null;
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/emailedLink')), 'Another browser session gets nothing.');
        $this->cookie = $opened;
        $this->travel(SignInLinks::SECOND_PRESS_SECONDS + 1)->seconds();
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/emailedLink')), 'Later, a used link does not work.');
        $this->assertCount(1, $this->openSessionsOf($person));
    }

    public function test_a_reset_link_pressed_twice_sets_the_password_once_and_signs_the_browser_in_once(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->browse('POST', '/signIn/reset', ['address' => $this->addressOf($person)]);
        $this->workQueue();
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::RESET_LINK, $this->addressOf($person)));
        $opened = $this->cookie;
        $form = ['password' => 'the password chosen once', 'passwordAgain' => 'the password chosen once'];

        $first = $this->pathOf($this->browse('POST', '/signIn/newPassword', $form));
        $changes = $this->passwordChanges($person->id);
        $inTurn = $this->pathOf($this->browse('POST', '/signIn/newPassword', $form));
        $this->cookie = $opened;
        $interleaved = $this->pathOf($this->browse('POST', '/signIn/newPassword', $form));

        $this->assertSame(['/signIn/security', '/signIn/security', '/signIn/security'], [$first, $inTurn, $interleaved]);

        $this->assertSame($changes, $this->passwordChanges($person->id), 'The password was set once.');
        $this->assertCount(1, $this->openSessionsOf($person));
        $this->browse('GET', '/signIn/security')->assertStatus(200);
    }

    public function test_a_reauthentication_link_pressed_twice_goes_back_to_the_client_and_gives_the_reauthentication_once(): void
    {
        $signedIn = $this->browserSignedIn();
        $reauthenticationId = $this->reauthenticationAskedFor($this->browserToken($signedIn['session']));
        $this->browse('POST', '/signIn/reauthentication/'.$reauthenticationId.'/link');
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::REAUTHENTICATION_LINK, $this->addressOf($signedIn['person'])));
        $opened = $this->cookie;

        $first = $this->browse('POST', '/signIn/reauthenticationLink');
        $givenAt = (new Reauthentication)->newQuery()->where('public_id', $reauthenticationId)->firstOrFail()->given_at;
        $inTurn = $this->browse('POST', '/signIn/reauthenticationLink');
        $this->cookie = $opened;
        $interleaved = $this->browse('POST', '/signIn/reauthenticationLink');

        foreach ([$first, $inTurn, $interleaved] as $response) {
            $this->assertStringEndsWith('/signedIn?state=state-of-the-sample-client', (string) $response->headers->get('Location'));
        }
        $this->assertNotNull($givenAt);
        $this->assertEquals($givenAt, (new Reauthentication)->newQuery()->where('public_id', $reauthenticationId)->firstOrFail()->given_at, 'The reauthentication was given once.');
    }

    public function test_a_confirming_link_pressed_twice_confirms_once_and_says_so_both_times(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $new = 'twice-'.Str::lower(Str::random(10)).'@example.org';
        $this->signInWithPassword($this->addressOf($person));
        $this->browse('POST', '/signIn/security/signInAddress', ['currentPassword' => self::PASSWORD, 'address' => $new]);
        $this->workQueue();
        $this->cookie = null;
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $new));
        $opened = $this->cookie;

        $first = $this->pathOf($this->browse('POST', '/signIn/confirmAddress'));
        $changes = (new SignInAddressChange)->newQuery()->where('person_id', $person->id)->count();
        $inTurn = $this->pathOf($this->browse('POST', '/signIn/confirmAddress'));
        $this->cookie = $opened;
        $interleaved = $this->pathOf($this->browse('POST', '/signIn/confirmAddress'));

        $this->assertSame(['/signIn/addressConfirmed', '/signIn/addressConfirmed', '/signIn/addressConfirmed'], [$first, $inTurn, $interleaved]);

        $this->assertSame($changes, (new SignInAddressChange)->newQuery()->where('person_id', $person->id)->count(), 'The address changed once.');
        $this->workQueue();
        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::UNDO_LINK, $this->addressOfChange($person->id)), 'One undo was sent.');
        $this->cookie = null;
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/confirmAddress')));
    }

    public function test_a_security_reauthentication_link_pressed_twice_goes_back_to_the_security_page_both_times(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $this->browse('POST', '/signIn/security/link', ['change' => 'password']);
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SECURITY_REAUTHENTICATION_LINK, $this->addressOf($person)));

        $first = $this->pathOf($this->browse('POST', '/signIn/securityLink'));
        $second = $this->pathOf($this->browse('POST', '/signIn/securityLink'));
        $this->assertSame(['/signIn/security', '/signIn/security'], [$first, $second]);
        $this->travel(SignInLinks::SECOND_PRESS_SECONDS + 1)->seconds();
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/securityLink')));
    }

    public function test_a_sign_in_press_that_loses_the_claim_to_a_crossing_press_is_answered_as_the_first(): void
    {
        $person = $this->people->withSignIn();
        $this->browse('POST', '/signIn/link', ['address' => $this->addressOf($person)]);
        $this->workQueue();
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SIGN_IN_LINK, $this->addressOf($person)));
        $this->crossedBy(function (SignInLink $link) use ($person): void {
            $started = $this->app->make(SignInSessionRepository::class)->start($person, SignInFactor::EmailedLink, 'A browser', $this->browserAddress);
            $this->app->make(SignInLinks::class)->recordStarted($link, $started, '/signIn/security');
        });

        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/emailedLink')));
        $this->assertCount(1, $this->openSessionsOf($person), 'The press signed the browser in to the session the first started.');
        $this->browse('GET', '/signIn/security')->assertStatus(200);
    }

    public function test_a_reset_press_that_loses_the_claim_to_a_crossing_press_sets_nothing_and_is_answered_as_the_first(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->browse('POST', '/signIn/reset', ['address' => $this->addressOf($person)]);
        $this->workQueue();
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::RESET_LINK, $this->addressOf($person)));
        $changes = $this->passwordChanges($person->id);
        $this->crossedBy(function (SignInLink $link) use ($person): void {
            $this->app->make(Passwords::class)->set($person, 'the password both presses sent');
            $started = $this->app->make(SignInSessionRepository::class)->start($person, SignInFactor::EmailedLink, 'A browser', $this->browserAddress);
            $this->app->make(SignInLinks::class)->recordStarted($link, $started, '/signIn/security');
        });

        $form = ['password' => 'the password both presses sent', 'passwordAgain' => 'the password both presses sent'];
        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/newPassword', $form)));
        $this->assertSame($changes + 1, $this->passwordChanges($person->id), 'The crossing press set the password, and the losing press set none.');
        $this->browse('GET', '/signIn/security')->assertStatus(200);
    }

    public function test_a_reauthentication_press_that_loses_the_claim_to_a_crossing_press_goes_back_to_the_client(): void
    {
        $signedIn = $this->browserSignedIn();
        $reauthenticationId = $this->reauthenticationAskedFor($this->browserToken($signedIn['session']));
        $this->browse('POST', '/signIn/reauthentication/'.$reauthenticationId.'/link');
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::REAUTHENTICATION_LINK, $this->addressOf($signedIn['person'])));
        $this->crossedBy(function () use ($reauthenticationId, $signedIn): void {
            $reauthentication = (new Reauthentication)->newQuery()->where('public_id', $reauthenticationId)->firstOrFail();
            $this->assertInstanceOf(Reauthentication::class, $this->app->make(ReauthenticationRepository::class)->grant($reauthentication, $signedIn['session'], SignInFactor::EmailedLink));
        });

        $response = $this->browse('POST', '/signIn/reauthenticationLink');
        $this->assertStringEndsWith('/signedIn?state=state-of-the-sample-client', (string) $response->headers->get('Location'));
    }

    public function test_a_confirming_press_that_loses_the_claim_to_a_crossing_press_says_it_is_done(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $new = 'crossed-'.Str::lower(Str::random(10)).'@example.org';
        $this->signInWithPassword($this->addressOf($person));
        $this->browse('POST', '/signIn/security/signInAddress', ['currentPassword' => self::PASSWORD, 'address' => $new]);
        $this->workQueue();
        $this->cookie = null;
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $new));
        $this->crossedBy(static function (): void {});

        $this->assertSame('/signIn/addressConfirmed', $this->pathOf($this->browse('POST', '/signIn/confirmAddress')));
    }

    public function test_an_undo_press_that_loses_the_claim_to_a_crossing_press_says_it_is_done(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $old = $this->addressOf($person);
        $new = 'undone-'.Str::lower(Str::random(10)).'@example.org';
        $this->signInWithPassword($old);
        $this->browse('POST', '/signIn/security/signInAddress', ['currentPassword' => self::PASSWORD, 'address' => $new]);
        $this->workQueue();
        $this->cookie = null;
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $new));
        $this->browse('POST', '/signIn/confirmAddress');
        $this->workQueue();
        $this->cookie = null;
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::UNDO_LINK, $old));
        $this->crossedBy(static function (): void {});

        $this->assertSame('/signIn/addressUndone', $this->pathOf($this->browse('POST', '/signIn/undoAddress')));
    }

    public function test_a_security_reauthentication_press_that_loses_the_claim_to_a_crossing_press_goes_to_the_change(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $this->browse('POST', '/signIn/security/link', ['change' => 'password']);
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SECURITY_REAUTHENTICATION_LINK, $this->addressOf($person)));
        $this->crossedBy(static function (): void {});

        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/securityLink')));
    }

    public function test_a_double_press_in_a_browser_that_pressed_a_link_before_is_known_with_either_cookie(): void
    {
        $person = $this->people->withSignIn();
        $address = $this->addressOf($person);
        $this->browse('POST', '/signIn/link', ['address' => $address]);
        $this->workQueue();
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SIGN_IN_LINK, $address));
        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/emailedLink')));
        $this->travel(SignInLinks::SECOND_PRESS_SECONDS + 1)->seconds();
        $this->browse('POST', '/signIn/link', ['address' => $address]);
        $this->workQueue();
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SIGN_IN_LINK, $address));
        $opened = $this->cookie;

        $first = $this->browse('POST', '/signIn/emailedLink');
        $inTurn = $this->browse('POST', '/signIn/emailedLink');
        $this->cookie = $opened;
        $interleaved = $this->browse('POST', '/signIn/emailedLink');

        $this->assertSame(['/signIn/security', '/signIn/security', '/signIn/security'], [$this->pathOf($first), $this->pathOf($inTurn), $this->pathOf($interleaved)]);
        $this->assertCount(1, $this->openSessionsOf($person));
        $this->browse('GET', '/signIn/security')->assertStatus(200);
    }

    public function test_a_double_press_that_began_at_the_authorization_address_returns_there_both_times_and_keeps_the_browser_known(): void
    {
        $person = $this->people->withSignIn();
        $address = $this->addressOf($person);
        $client = $this->callers->client();
        $authorize = '/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client']->public_id,
            'redirect_uri' => $client['returnAddress'],
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', Str::random(64), true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => 'state-'.Str::random(16),
            'scope' => 'everything',
        ]);
        $this->assertSame('/signIn', $this->pathOf($this->browse('GET', $authorize)));
        $this->browse('POST', '/signIn/link', ['address' => $address]);
        $this->workQueue();
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SIGN_IN_LINK, $address));
        $opened = $this->cookie;

        $first = $this->pathOf($this->browse('POST', '/signIn/emailedLink'));
        $this->cookie = $opened;
        $interleaved = $this->pathOf($this->browse('POST', '/signIn/emailedLink'));

        $this->assertSame('/oauth/authorize', parse_url($first, PHP_URL_PATH));
        $this->assertSame($first, $interleaved, 'The second press is sent where the first went.');
        $this->assertNotSame([], data_get($this->sessionValues(), KnownBrowsers::SESSION_KEY, []), 'The browser is still known to have signed in with the address.');
        $this->assertCount(1, $this->openSessionsOf($person));
    }

    /**
     * Make the next read of a link a press makes find it usable, and have another press of the same
     * browser use it at that moment and do what it did: the press then loses the claim, as one that
     * crosses a press of the same link does.
     *
     * @param  callable(SignInLink): void  $firstPress  What the other press did once it held the link.
     */
    private function crossedBy(callable $firstPress): void
    {
        $crossed = false;
        $this->app->make('events')->listen('eloquent.retrieved: '.SignInLink::class, function (SignInLink $read) use (&$crossed, $firstPress): void {
            $request = $this->app->make('request');
            if ($crossed || $read->used_at !== null || $request->method() !== 'POST') {
                return;
            }
            $crossed = true;
            $link = (new SignInLink)->newQuery()->whereKey($read->id)->firstOrFail();
            $this->assertTrue($this->app->make(SignInLinks::class)->claim($link, $request->session()));
            $firstPress($link);
        });
    }

    /**
     * How many times a person's password was written, by the trail.
     *
     * @param  int  $personKey  The person's row key.
     */
    private function passwordChanges(int $personKey): int
    {
        $passwordId = DB::table('passwords')->where('person_id', $personKey)->value('public_id');

        return DB::table('audit_entries')->where('record_type', 'password')->where('record_public_id', $passwordId)->count();
    }

    /**
     * The address a person's latest change of sign-in address replaced.
     *
     * @param  int  $personKey  The person's row key.
     */
    private function addressOfChange(int $personKey): string
    {
        return (string) (new SignInAddressChange)->newQuery()->where('person_id', $personKey)->orderByDesc('id')->value('previous_address');
    }
}
