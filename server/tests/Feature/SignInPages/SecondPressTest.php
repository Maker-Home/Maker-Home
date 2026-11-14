<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Models\People\SignInAddressChange;
use App\Models\SignIn\FreshProof;
use App\Services\SignInPages\SignInLinks;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A link pressed twice (docs/design.md SEC-20, R96): a second press from the same browser within a few
 * seconds, whether it arrives with the browser session the first press came with (the two interleaved)
 * or with the one the first press gave (the two in turn), is answered as the first was and does nothing
 * again: a sign-in keeps the browser signed in to the session the first press started, a proof's link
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

    public function test_a_proof_link_pressed_twice_goes_back_to_the_client_and_gives_the_proof_once(): void
    {
        $signedIn = $this->browserSignedIn();
        $proofId = $this->proofAskedFor($this->browserToken($signedIn['session']));
        $this->browse('POST', '/signIn/freshProof/'.$proofId.'/link');
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::FRESH_PROOF_LINK, $this->addressOf($signedIn['person'])));
        $opened = $this->cookie;

        $first = $this->browse('POST', '/signIn/freshProofLink');
        $givenAt = (new FreshProof)->newQuery()->where('public_id', $proofId)->firstOrFail()->given_at;
        $inTurn = $this->browse('POST', '/signIn/freshProofLink');
        $this->cookie = $opened;
        $interleaved = $this->browse('POST', '/signIn/freshProofLink');

        foreach ([$first, $inTurn, $interleaved] as $answer) {
            $this->assertStringEndsWith('/signedIn?state=state-of-the-sample-client', (string) $answer->headers->get('Location'));
        }
        $this->assertNotNull($givenAt);
        $this->assertEquals($givenAt, (new FreshProof)->newQuery()->where('public_id', $proofId)->firstOrFail()->given_at, 'The proof was given once.');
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
        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::UNDO_LINK, $this->addressOfChange($person->id)), 'One undo was sent.');
        $this->cookie = null;
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/confirmAddress')));
    }

    public function test_a_security_proof_link_pressed_twice_goes_back_to_the_security_page_both_times(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $this->browse('POST', '/signIn/security/link', ['change' => 'password']);
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SECURITY_PROOF_LINK, $this->addressOf($person)));

        $first = $this->pathOf($this->browse('POST', '/signIn/securityLink'));
        $second = $this->pathOf($this->browse('POST', '/signIn/securityLink'));
        $this->assertSame(['/signIn/security', '/signIn/security'], [$first, $second]);
        $this->travel(SignInLinks::SECOND_PRESS_SECONDS + 1)->seconds();
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/securityLink')));
    }

    /**
     * How many times a person's password was written, by the trail.
     *
     * @param  int  $personKey  The person's row key.
     */
    private function passwordChanges(int $personKey): int
    {
        $passwordId = DB::table('passwords')->where('person_id', $personKey)->value('public_id');

        return DB::table('audit_entries')->where('record_kind', 'password')->where('record_public_id', $passwordId)->count();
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
