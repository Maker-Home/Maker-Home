<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Contracts\People\PersonRepository;
use App\Enums\SignInPages\LinkType;
use App\Models\People\Person;
use App\Services\SignInPages\SignInLinks;
use Illuminate\Support\Facades\DB;

/**
 * The operation confirmMessageAddressFromLink (docs/design.md SEC-14, SEC-32, API-13, R96, R242): the
 * press of the link for an address typed for messages, opened on the frontend, confirms the address,
 * signs nobody in and answers 204; a second press moments later is answered as the first; a link whose
 * person may no longer sign in opens, naming nobody, and is refused at the press; a press naming an
 * opening replaced since, a browser with a link of another type open, and a key without the mark are
 * each refused, with nothing changed.
 */
final class ConfirmMessageAddressFromLinkTest extends FrontendSignInLinksTestCase
{
    public function test_a_press_confirms_the_address_and_a_second_press_is_answered_as_the_first(): void
    {
        $person = $this->people->withSignIn();
        [, $secret] = $this->typedAddress($person);
        $handle = $this->opened($secret);

        $confirmed = $this->pass('messageAddressConfirmations', null, $handle);

        $confirmed->assertStatus(204)->assertNoContent();
        $this->assertTrue($this->isConfirmed($person));
        $this->assertSame([], $this->openSessionsOf($person), 'Confirming signs nobody in.');
        $this->pass('messageAddressConfirmations', null, $this->handleOf($confirmed))->assertStatus(204);
    }

    public function test_a_link_whose_person_may_no_longer_sign_in_opens_and_is_refused_at_the_press(): void
    {
        $person = $this->people->withSignIn();
        [, $secret] = $this->typedAddress($person);
        $this->suspend($person);
        $handle = $this->opened($secret);

        $this->pass('messageAddressConfirmations', null, $handle)->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');

        $this->assertFalse($this->isConfirmed($person));
        $this->assertNull($this->linkOf($secret)->used_at);
    }

    public function test_a_press_naming_an_opening_replaced_since_changes_nothing(): void
    {
        $person = $this->people->withSignIn();
        [, $secret] = $this->typedAddress($person);
        $shown = $this->pass('openedLinks', ['secret' => $secret]);
        $later = $this->pass('openedLinks', ['secret' => self::secretOf($this->app->make(SignInLinks::class)->issue($this->people->withSignIn(), LinkType::SignIn)->url)], $this->handleOf($shown));

        $this->pass('messageAddressConfirmations', ['openingId' => (string) $shown->json('openingId')], $this->handleOf($later))
            ->assertStatus(409)->assertJsonPath('error.code', 'anotherLinkOpened');

        $this->assertFalse($this->isConfirmed($person));
        $this->assertNull($this->linkOf($secret)->used_at);
    }

    public function test_a_browser_with_a_link_of_another_type_open_is_answered_link_not_working(): void
    {
        $person = $this->people->withSignIn();
        $signIn = $this->app->make(SignInLinks::class)->issue($person, LinkType::SignIn);

        $this->pass('messageAddressConfirmations', null, $this->opened(self::secretOf($signIn->url)))
            ->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');

        $this->assertNull($this->linkOf(self::secretOf($signIn->url))->used_at);
    }

    public function test_a_key_without_the_mark_is_refused_before_anything_is_read(): void
    {
        $person = $this->people->withSignIn();
        [, $secret] = $this->typedAddress($person);
        $handle = $this->opened($secret);
        $sessions = DB::table('laravel_sessions')->count();

        $this->pass('messageAddressConfirmations', null, $handle, $this->unmarkedKey())
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertFalse($this->isConfirmed($person));
        $this->assertSame($sessions, DB::table('laravel_sessions')->count());
    }

    /**
     * Whether the address the person's messages go to is confirmed.
     *
     * @param  Person  $person  The person.
     */
    private function isConfirmed(Person $person): bool
    {
        return $this->app->make(PersonRepository::class)->getMessageEmail($person)?->confirmed_at !== null;
    }
}
