<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Enums\RateLimits\SecurityEventType;
use App\Enums\SignInPages\LinkType;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInLinks;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * A double press is one press (docs/design.md SEC-20, R96): a second press of a link moments later, with
 * the handle the first answered or with the one the first came with, which names nothing now, is
 * answered as the first, signed in to the session the first started and setting nothing again; a second
 * press that sets a password does so only with the password the first set, and another is counted as a
 * guess, signs nobody in and ends the note; a browser that pressed nothing is signed in by none of it.
 */
final class DoublePressTest extends FrontendSignInLinksTestCase
{
    public function test_a_sign_in_link_pressed_again_with_either_handle_is_answered_as_the_first(): void
    {
        $person = $this->people->withSignIn();
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::SignIn);
        $handle = $this->opened(self::secretOf($issued->address));

        $first = $this->press($handle);
        $withNew = $this->press($this->handleOf($first));
        $withOld = $this->press($handle);
        $stranger = $this->press($this->frontends->handle($this->frontend));

        foreach ([$first, $withNew, $withOld] as $answer) {
            $answer->assertStatus(200);
            $this->assertSame(['state' => 'signedIn'], ApiTestCase::withoutTags($answer->json()));
        }
        $stranger->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');
        $this->assertCount(1, $this->openSessionsOf($person), 'The second presses started nothing new.');
    }

    public function test_a_password_set_again_with_the_old_handle_and_the_same_password_is_answered_as_the_first(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::Reset);
        $handle = $this->opened(self::secretOf($issued->address));

        $first = $this->pass('newPasswords', ['password' => 'the first new password chosen'], $handle);
        $again = $this->pass('newPasswords', ['password' => 'the first new password chosen'], $handle);

        $first->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $again->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $this->assertTrue($this->app->make(Passwords::class)->matches($person, 'the first new password chosen'));
        $this->assertCount(1, $this->openSessionsOf($person));
    }

    public function test_a_password_set_again_with_the_old_handle_and_another_password_signs_nobody_in_and_ends_the_note(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::Reset);
        $handle = $this->opened(self::secretOf($issued->address));
        $wrongBefore = (int) DB::table('security_events')->where('type', SecurityEventType::WrongPassword->value)->sum('count');

        $first = $this->pass('newPasswords', ['password' => 'the first new password chosen'], $handle);
        $other = $this->pass('newPasswords', ['password' => 'another password typed after'], $handle);
        $right = $this->pass('newPasswords', ['password' => 'the first new password chosen'], $handle);

        $first->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $other->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');
        $right->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');
        $passwords = $this->app->make(Passwords::class);
        $this->assertTrue($passwords->matches($person, 'the first new password chosen'));
        $this->assertFalse($passwords->matches($person, 'another password typed after'));
        $this->assertCount(1, $this->openSessionsOf($person));
        $this->assertSame($wrongBefore + 1, (int) DB::table('security_events')->where('type', SecurityEventType::WrongPassword->value)->sum('count'), 'The other password is counted as a guess.');
    }
}
