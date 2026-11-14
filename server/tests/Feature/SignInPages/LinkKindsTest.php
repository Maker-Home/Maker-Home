<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Enums\SignInPages\LinkKind;
use App\Models\People\Person;
use App\Models\People\SignInAddressChange;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInLinks;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Str;

/**
 * A link does exactly one thing (docs/design.md SEC-20, SEC-32): each page acts only on a link of its
 * own kind, so a link that confirms an address, gives a proof or allows a change pressed on the page
 * that signs in or sets a password does nothing there, and a sign-in link pressed on the page that
 * confirms an address or sets a password does nothing either. The page an emailed sign-in link opens
 * says whose sign-in it is, and that pressing replaces the sign-in of anybody else.
 */
final class LinkKindsTest extends SignInPagesTestCase
{
    public function test_a_link_of_another_kind_does_nothing_on_the_pages_that_sign_in_or_set_a_password(): void
    {
        $person = $this->people->withSignIn();
        $address = $this->addressOf($person);
        $links = $this->app->make(SignInLinks::class);
        $others = [
            $links->issue($person, LinkKind::SignInAddress, newAddress: 'other-'.Str::lower(Str::random(8)).'@example.org'),
            $links->issue($person, LinkKind::UndoSignInAddress, change: $this->changeOf($person)),
        ];
        foreach ($others as $issued) {
            $this->cookie = null;
            $this->browse('GET', (string) parse_url($issued->address, PHP_URL_PATH));

            $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/emailedLink')), $issued->link->kind->value.' signs nobody in.');
            $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/newPassword', ['password' => 'set from the wrong link', 'passwordAgain' => 'set from the wrong link'])));
            $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/freshProofLink')));
            $this->assertNull($issued->link->refresh()->used_at, 'The link is left as it was.');
        }

        $this->assertSame([], $this->openSessionsOf($person));
        $this->assertFalse($this->app->make(Passwords::class)->has($person));
        $this->assertSame($address, $this->addressOf($person));
    }

    public function test_a_proof_link_does_nothing_on_the_pages_that_sign_in_or_set_a_password(): void
    {
        $signedIn = $this->browserSignedIn();
        $proofId = $this->proofAskedFor($this->browserToken($signedIn['session']));
        $this->browse('POST', '/signIn/freshProof/'.$proofId.'/link');
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::FRESH_PROOF_LINK, $this->addressOf($signedIn['person'])));

        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/emailedLink')));
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/newPassword', ['password' => 'set from the wrong link', 'passwordAgain' => 'set from the wrong link'])));
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/confirmAddress')));

        $this->assertCount(1, $this->openSessionsOf($signedIn['person']));
        $this->assertTrue($this->app->make(Passwords::class)->matches($signedIn['person'], self::PASSWORD));
        $this->assertStringEndsWith('state=state-of-the-sample-client', (string) $this->browse('POST', '/signIn/freshProofLink')->headers->get('Location'), 'On its own page it still gives the proof.');
    }

    public function test_a_sign_in_link_does_nothing_on_the_pages_that_confirm_an_address_set_a_password_or_allow_a_change(): void
    {
        $person = $this->people->withSignIn();
        $address = $this->addressOf($person);
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkKind::SignIn);
        $this->browse('GET', (string) parse_url($issued->address, PHP_URL_PATH));

        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/confirmAddress')));
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/newPassword', ['password' => 'set from the wrong link', 'passwordAgain' => 'set from the wrong link'])));
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/undoAddress')));
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/securityLink')));

        $this->assertNull($issued->link->refresh()->used_at);
        $this->assertSame([], $this->openSessionsOf($person));
        $this->assertFalse($this->app->make(Passwords::class)->has($person));
        $this->assertSame($address, $this->addressOf($person));
        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/emailedLink')), 'On its own page it still signs in.');
    }

    public function test_the_emailed_link_page_names_whose_sign_in_it_is_and_what_pressing_replaces(): void
    {
        $person = $this->people->withSignIn();
        $other = $this->people->withSignIn();
        $this->givePassword($other);
        $this->signInWithPassword($this->addressOf($other));
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkKind::SignIn);

        $this->browse('GET', (string) parse_url($issued->address, PHP_URL_PATH));
        $page = $this->browse('GET', '/signIn/emailedLink');

        $page->assertStatus(200)->assertSee($person->name)->assertSee($this->addressOf($person));
        $page->assertSee('This browser is signed in as '.$other->name.'. Pressing the button signs that out and signs in '.$person->name.' instead.');
        $this->cookie = null;
        $this->browse('GET', (string) parse_url($this->app->make(SignInLinks::class)->issue($person, LinkKind::SignIn)->address, PHP_URL_PATH));
        $this->browse('GET', '/signIn/emailedLink')->assertSee($person->name)->assertDontSee('This browser is signed in as');
    }

    /**
     * A change of a person's sign-in address on file for them: their first one, which an undo's link may
     * name, though it can never be undone.
     *
     * @param  Person  $person  The person.
     */
    private function changeOf(Person $person): SignInAddressChange
    {
        return (new SignInAddressChange)->newQuery()->where('person_id', $person->id)->orderByDesc('id')->firstOrFail();
    }
}
