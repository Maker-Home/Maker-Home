<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\SignInPages\LinkType;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInLinks;
use Tests\ApiTestCase;

/**
 * The second factor before anything is given (docs/design.md SEC-2, R141): a sign-in link pressed by a
 * person who has a second factor leaves the browser part way through a sign-in, with no sign-in session
 * started, and a reset link of such a person says so when opened and changes nothing until the factor is
 * given for it in the same browser, a factor set up while the password is being set included: whether
 * one stands is read again under the person's lock, in the press's transaction.
 */
final class SecondFactorFirstTest extends FrontendSignInLinksTestCase
{
    public function test_a_sign_in_link_of_a_person_with_a_second_factor_signs_nobody_in_until_it_is_given(): void
    {
        $made = $this->withAuthenticator();
        $issued = $this->app->make(SignInLinks::class)->issue($made['person'], LinkType::SignIn);
        $handle = $this->opened(self::secretOf($issued->address));
        $this->pass('openedLinks', ['secret' => self::secretOf($issued->address)], $handle)->assertJsonPath('secondFactorFirst', false);

        $pressed = $this->press($handle);

        $pressed->assertStatus(200);
        $this->assertSame(['state' => 'secondFactorNeeded'], ApiTestCase::withoutTags($pressed->json()));
        $this->assertSame([], $this->openSessionsOf($made['person']), 'No sign-in session is started before the second factor.');
    }

    public function test_a_reset_link_of_a_person_with_a_second_factor_asks_it_first_and_changes_nothing(): void
    {
        $made = $this->withAuthenticator();
        $issued = $this->app->make(SignInLinks::class)->issue($made['person'], LinkType::Reset);
        $opened = $this->pass('openedLinks', ['secret' => self::secretOf($issued->address)]);
        $opened->assertStatus(200)->assertJsonPath('type', 'passwordReset')->assertJsonPath('secondFactorFirst', true);

        $waits = $this->pass('newPasswords', ['password' => 'a long enough new password'], $this->handleOf($opened));

        $waits->assertStatus(200);
        $this->assertSame(['state' => 'secondFactorNeeded'], ApiTestCase::withoutTags($waits->json()));
        $this->assertTrue($this->app->make(Passwords::class)->matches($made['person'], self::PASSWORD), 'Nothing changed.');
        $this->assertNull($this->linkOf(self::secretOf($issued->address))->used_at, 'The link stays unused.');
        $this->assertSame([], $this->openSessionsOf($made['person']));
    }

    public function test_a_factor_set_up_while_a_password_is_set_from_a_link_is_asked_first_and_nothing_changes(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::Reset);
        $handle = $this->opened(self::secretOf($issued->address));
        $done = false;
        $this->app->instance(SecondFactorStep::class, new FactorSetUpMeanwhile($this->app->make(SecondFactorStep::class), function () use ($person, &$done): void {
            if (! $done) {
                $done = true;
                $this->withAuthenticator($person);
            }
        }));

        $answered = $this->pass('newPasswords', ['password' => 'a long enough new password'], $handle);

        $this->assertTrue($done, 'The factor was set up between the questions and the press.');
        $answered->assertStatus(200);
        $this->assertSame(['state' => 'secondFactorNeeded'], ApiTestCase::withoutTags($answered->json()));
        $this->assertTrue($this->app->make(Passwords::class)->matches($person, self::PASSWORD), 'The password is not changed before the factor is given.');
        $this->assertNull($this->linkOf(self::secretOf($issued->address))->used_at, 'The link stays unused.');
        $this->assertSame([], $this->openSessionsOf($person));
    }
}
