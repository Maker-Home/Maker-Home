<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

use App\Contracts\SignIn\SecondFactorStep;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignInPages\LinkType;
use App\Models\SignIn\SignInSession;
use App\Models\SignInPages\SignInLink;
use App\Services\SecondFactorPages\SecondFactorPagesStep;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInLinks;
use Database\Fixtures\CallerFixture;
use Tests\Support\SecondFactorPages\RefusingFinish;

/**
 * The second factor before a set-up or reset link sets a password (docs/design.md SEC-2, SEC-20, SEC-59):
 * the mailbox alone never replaces the password of a person who has a second factor, ends their other
 * sessions or uses the link up; once they give the factor in that browser for that link, the password is
 * set and the browser is signed in with both factors.
 */
final class LinkStepTest extends SecondFactorPagesTestCase
{
    public function test_a_reset_link_changes_nothing_until_the_second_factor_is_given_then_signs_in_with_both(): void
    {
        $made = $this->withAuthenticator();
        $person = $made['person'];
        $other = $this->app->make(SignInSessionRepository::class)->start($person, SignInFactor::Password, CallerFixture::DEVICE, CallerFixture::ADDRESS);
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::Reset);
        $this->cookie = null;

        $this->browse('GET', self::linkPath($issued->url));
        $this->assertSame('/signIn/secondFactor/link', $this->pathOf($this->browse('GET', '/signIn/newPassword')), 'The new password page asks for the second factor first.');
        $early = $this->browse('POST', '/signIn/newPassword', ['password' => 'a password chosen too early', 'passwordAgain' => 'a password chosen too early']);

        $this->assertSame('/signIn/secondFactor/link', $this->pathOf($early));
        $passwords = $this->app->make(Passwords::class);
        $this->assertTrue($passwords->matches($person, self::PASSWORD), 'Nothing changed on the mailbox alone.');
        $this->assertNull($this->link($issued->link)->used_at, 'The link is left unused.');
        $this->assertNull((new SignInSession)->newQuery()->whereKey($other->id)->firstOrFail()->ended_at);
        $this->browse('GET', '/signIn/secondFactor/link')->assertStatus(200)->assertSee('Before this link continues, verify with your second factor.');

        $wrong = $this->browse('POST', '/signIn/secondFactor/link/code', ['code' => $this->wrongCode($made['secret'])]);
        $this->assertSame('/signIn/secondFactor/link', $this->pathOf($wrong));
        $given = $this->browse('POST', '/signIn/secondFactor/link/code', ['code' => $this->nextCode($made['secret'])]);
        $this->assertSame('/signIn/newPassword', $this->pathOf($given));
        $set = $this->browse('POST', '/signIn/newPassword', ['password' => 'the password after the reset', 'passwordAgain' => 'the password after the reset']);

        $this->assertSame('/signIn/security', $this->pathOf($set));
        $this->assertTrue($passwords->matches($person, 'the password after the reset'));
        $this->assertNotNull($this->link($issued->link)->used_at);
        $this->assertNotNull((new SignInSession)->newQuery()->whereKey($other->id)->firstOrFail()->ended_at);
        $open = $this->sessionsOf($person);
        $this->assertCount(1, $open);
        $this->assertNotNull($open[0]->emailed_link_proven_at);
        $this->assertNotNull($open[0]->authenticator_code_proven_at, 'The browser is signed in with both factors.');
    }

    public function test_a_second_factor_given_for_one_link_does_not_open_another_and_a_person_with_none_needs_no_step(): void
    {
        $made = $this->withAuthenticator();
        $links = $this->app->make(SignInLinks::class);
        $first = $links->issue($made['person'], LinkType::Reset);
        $this->browse('GET', self::linkPath($first->url));
        $this->browse('POST', '/signIn/secondFactor/link/code', ['code' => $this->nextCode($made['secret'])]);
        $second = $links->issue($made['person'], LinkType::Reset);

        $this->browse('GET', self::linkPath($second->url));

        $this->assertSame('/signIn/secondFactor/link', $this->pathOf($this->browse('POST', '/signIn/newPassword', ['password' => 'another password entirely', 'passwordAgain' => 'another password entirely'])));
        $this->assertTrue($this->app->make(Passwords::class)->matches($made['person'], self::PASSWORD));
        $member = $this->people->withSignIn();
        $this->assertNull($this->step()->getLinkStep($links->issue($member, LinkType::Reset)->link));
    }

    public function test_a_finish_the_step_refuses_after_the_factor_was_given_sets_no_password_and_leaves_the_link_unused(): void
    {
        $made = $this->withAuthenticator();
        $issued = $this->app->make(SignInLinks::class)->issue($made['person'], LinkType::Reset);
        $this->cookie = null;
        $this->browse('GET', self::linkPath($issued->url));
        $this->browse('POST', '/signIn/secondFactor/link/code', ['code' => $this->nextCode($made['secret'])]);
        $this->swap(SecondFactorStep::class, new RefusingFinish($this->app->make(SecondFactorPagesStep::class)));

        $set = $this->browse('POST', '/signIn/newPassword', ['password' => 'the password after the reset', 'passwordAgain' => 'the password after the reset']);

        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($set));
        $this->assertTrue($this->app->make(Passwords::class)->matches($made['person'], self::PASSWORD), 'The new password was rolled back with the refused finish.');
        $this->assertNull($this->link($issued->link)->used_at);
        $this->assertSame([], $this->sessionsOf($made['person']));
        $this->assertSame([], $this->log->messages('error'));
    }

    public function test_a_right_code_pressed_twice_at_the_link_step_is_one_answer(): void
    {
        $made = $this->withAuthenticator();
        $issued = $this->app->make(SignInLinks::class)->issue($made['person'], LinkType::Reset);
        $this->cookie = null;
        $this->browse('GET', self::linkPath($issued->url));
        $code = $this->nextCode($made['secret']);

        $first = $this->browse('POST', '/signIn/secondFactor/link/code', ['code' => $code]);
        $second = $this->browse('POST', '/signIn/secondFactor/link/code', ['code' => $code]);

        $this->assertSame('/signIn/newPassword', $this->pathOf($first));
        $this->assertSame('/signIn/newPassword', $this->pathOf($second), 'The second press goes where the first did.');
        $this->assertSame([], $this->log->messages('warning'), 'Nothing was checked again, refused or counted.');
    }

    /**
     * A link read again from the database.
     *
     * @param  SignInLink  $link  The link as the test holds it.
     */
    private function link(SignInLink $link): SignInLink
    {
        return (new SignInLink)->newQuery()->whereKey($link->id)->firstOrFail();
    }
}
