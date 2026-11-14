<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Enums\SignInPages\LinkKind;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInLinks;

/**
 * A double press is one press (docs/design.md SEC-20, R96): a second press of a link moments later, with
 * the handle the first answered or with the one the first came with, which names nothing now, is
 * answered as the first, signed in to the session the first started and setting nothing again, even with
 * another password; a browser that pressed nothing is signed in by none of it.
 */
final class DoublePressTest extends FrontendSignInLinksTestCase
{
    public function test_a_sign_in_link_pressed_again_with_either_handle_is_answered_as_the_first(): void
    {
        $person = $this->people->withSignIn();
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkKind::SignIn);
        $handle = $this->opened(self::secretOf($issued->address));

        $first = $this->press($handle);
        $withNew = $this->press($this->handleOf($first));
        $withOld = $this->press($handle);
        $stranger = $this->press($this->frontends->handle($this->frontend));

        foreach ([$first, $withNew, $withOld] as $answer) {
            $answer->assertStatus(200);
            $this->assertSame(['state' => 'signedIn'], $answer->json());
        }
        $stranger->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');
        $this->assertCount(1, $this->openSessionsOf($person), 'The second presses started nothing new.');
    }

    public function test_a_password_set_again_with_the_old_handle_and_another_password_sets_nothing(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkKind::Reset);
        $handle = $this->opened(self::secretOf($issued->address));

        $first = $this->pass('newPasswords', ['password' => 'the first new password chosen'], $handle);
        $again = $this->pass('newPasswords', ['password' => 'another password typed after'], $handle);

        $first->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $again->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $passwords = $this->app->make(Passwords::class);
        $this->assertTrue($passwords->matches($person, 'the first new password chosen'));
        $this->assertFalse($passwords->matches($person, 'another password typed after'));
        $this->assertCount(1, $this->openSessionsOf($person));
    }
}
