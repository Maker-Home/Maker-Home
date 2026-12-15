<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Enums\SignInPages\LinkType;
use App\Services\SignInPages\SignInLinks;
use Illuminate\Support\Facades\DB;

/**
 * The operation undoSignInAddressFromLink (docs/design.md MEM-21, SEC-32, API-13, R95, R96): the press of
 * the undo's link, opened on the frontend, puts the old address back, ends every sign-in session of the
 * person and answers 204; a second press moments later is answered as the first; a link whose person may
 * no longer sign in opens, naming nobody, and is refused at the press; a press naming an opening replaced
 * since, a browser with a link of another type open, and a key without the mark are each refused, with
 * nothing changed.
 */
final class UndoSignInAddressFromLinkTest extends FrontendSignInLinksTestCase
{
    public function test_a_press_puts_the_old_address_back_and_a_second_press_is_answered_as_the_first(): void
    {
        $person = $this->people->withSignIn();
        [$old, , $undo] = $this->ownChange($person);
        $this->callers->signedIn($person);
        $handle = $this->opened($undo);

        $undone = $this->pass('signInAddressUndos', null, $handle);

        $undone->assertStatus(204)->assertNoContent();
        $this->assertSame($old, $this->addressOf($person));
        $this->assertSame([], $this->openSessionsOf($person), 'Every sign-in session of the person ends.');
        $this->pass('signInAddressUndos', null, $this->handleOf($undone))->assertStatus(204);
    }

    public function test_a_link_whose_person_may_no_longer_sign_in_opens_and_is_refused_at_the_press(): void
    {
        $person = $this->people->withSignIn();
        [, $new, $undo] = $this->ownChange($person);
        $this->suspend($person);
        $handle = $this->opened($undo);

        $this->pass('signInAddressUndos', null, $handle)->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');

        $this->assertSame($new, $this->addressOf($person));
        $this->assertNull($this->linkOf($undo)->used_at);
    }

    public function test_a_press_naming_an_opening_replaced_since_changes_nothing(): void
    {
        $person = $this->people->withSignIn();
        [, $new, $undo] = $this->ownChange($person);
        $shown = $this->pass('openedLinks', ['secret' => $undo]);
        $later = $this->pass('openedLinks', ['secret' => self::secretOf($this->app->make(SignInLinks::class)->issue($this->people->withSignIn(), LinkType::SignIn)->url)], $this->handleOf($shown));

        $this->pass('signInAddressUndos', ['openingId' => (string) $shown->json('openingId')], $this->handleOf($later))
            ->assertStatus(409)->assertJsonPath('error.code', 'anotherLinkOpened');

        $this->assertSame($new, $this->addressOf($person));
        $this->assertNull($this->linkOf($undo)->used_at);
    }

    public function test_a_browser_with_a_link_of_another_type_open_is_answered_link_not_working(): void
    {
        $person = $this->people->withSignIn();
        $signIn = $this->app->make(SignInLinks::class)->issue($person, LinkType::SignIn);

        $this->pass('signInAddressUndos', null, $this->opened(self::secretOf($signIn->url)))
            ->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');

        $this->assertNull($this->linkOf(self::secretOf($signIn->url))->used_at);
    }

    public function test_a_key_without_the_mark_is_refused_before_anything_is_read(): void
    {
        $person = $this->people->withSignIn();
        [, $new, $undo] = $this->ownChange($person);
        $handle = $this->opened($undo);
        $sessions = DB::table('laravel_sessions')->count();

        $this->pass('signInAddressUndos', null, $handle, $this->unmarkedKey())
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame($new, $this->addressOf($person));
        $this->assertSame($sessions, DB::table('laravel_sessions')->count());
    }
}
