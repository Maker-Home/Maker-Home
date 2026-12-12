<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignIn\SignInSessionEnd;
use App\Enums\SignInPages\LinkType;
use App\Models\SignIn\SignInSession;
use App\Services\SignInPages\LinkMessages;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInLinks;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\SignInPages\SignInPagesSettings;
use Database\Fixtures\CallerFixture;
use Illuminate\Support\Str;
use Tests\Support\Events\ClassTaught;

/**
 * Choosing a password from a set-up link or a reset link (docs/design.md SEC-16, SEC-20, SEC-21, OPS-31):
 * asking for a reset is answered the same for every address; the page asks for the least length the
 * account asks and no type of character; choosing one uses the link up, ends every other browser's
 * sign-in session, says so with `password.changed` where there was a password before, and signs the
 * browser in; and a set-up link lives the time of its own setting.
 */
final class NewPasswordTest extends SignInPagesTestCase
{
    public function test_asking_for_a_reset_is_answered_the_same_for_a_known_and_an_unknown_address(): void
    {
        $known = $this->people->withSignIn();
        $answers = [];
        foreach ([$this->addressOf($known), 'nobody-'.Str::lower(Str::random(10)).'@example.org'] as $address) {
            $this->cookie = null;
            $answer = $this->browse('POST', '/signIn/reset', ['address' => $address]);
            $answers[] = [$answer->getStatusCode(), $this->pathOf($answer)];
        }

        $this->assertSame($answers[0], $answers[1]);
        $this->assertSame(2, $this->waitingJobs());
        $this->workQueue();
        $this->assertCount(1, $this->notifier->sent);
        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::RESET_LINK, $this->addressOf($known)));
    }

    public function test_a_reset_link_sets_the_password_ends_the_other_sessions_and_signs_the_browser_in(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person, 'the password before the reset');
        $other = $this->app->make(SignInSessionRepository::class)->start($person, SignInFactor::Password, CallerFixture::DEVICE, CallerFixture::ADDRESS);
        $this->browse('POST', '/signIn/reset', ['address' => $this->addressOf($person)]);
        $this->workQueue();
        $link = $this->linkSentTo(SignInPagesNotices::RESET_LINK, $this->addressOf($person));
        $this->cookie = null;

        $page = $this->follow($this->browse('GET', $link));
        $page->assertStatus(200)->assertSee('Choose a new password')->assertSee('at least 8 characters. We suggest 15 or more.');
        $short = $this->browse('POST', '/signIn/newPassword', ['password' => 'short 7', 'passwordAgain' => 'short 7']);
        $this->assertSame('/signIn/newPassword', $this->pathOf($short));
        $this->follow($short)->assertSee('A password has at least 8 characters.');
        $set = $this->browse('POST', '/signIn/newPassword', ['password' => 'the password after the reset', 'passwordAgain' => 'the password after the reset']);

        $this->assertSame('/signIn/security', $this->pathOf($set));
        $passwords = $this->app->make(Passwords::class);
        $this->assertTrue($passwords->matches($person, 'the password after the reset'));
        $this->assertFalse($passwords->matches($person, 'the password before the reset'));
        $this->assertSame(SignInSessionEnd::PasswordChanged, (new SignInSession)->newQuery()->whereKey($other->id)->firstOrFail()->end_reason);
        $open = $this->openSessionsOf($person);
        $this->assertCount(1, $open);
        $this->assertNotNull($open[0]->emailed_link_proven_at);
        $this->assertContains([HookName::PasswordChanged, ['personId' => $person->public_id], []], $this->hooks->announced);
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', $link)), 'The link works once.');
    }

    public function test_two_passwords_that_differ_are_refused_and_the_link_still_works(): void
    {
        $person = $this->people->withSignIn();
        $this->app->make(LinkMessages::class)->sendToSignInAddress($person, LinkType::Reset);
        $link = $this->linkSentTo(SignInPagesNotices::RESET_LINK, $this->addressOf($person));
        $this->browse('GET', $link);

        $refused = $this->browse('POST', '/signIn/newPassword', ['password' => 'a long enough password one', 'passwordAgain' => 'a long enough password two']);

        $this->assertSame(302, $refused->getStatusCode());
        $this->assertFalse($this->app->make(Passwords::class)->has($person));
        $this->browse('GET', '/signIn/newPassword')->assertStatus(200)->assertSee('Choose a new password');
    }

    public function test_a_set_up_link_lives_its_own_setting_and_a_first_password_announces_no_change(): void
    {
        $person = $this->people->withSignIn();
        $this->settings->set(SignInPagesSettings::SET_UP_LINK_SECONDS, 7200);
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::SetUp);
        $this->assertSame(7200, (int) round($issued->link->created_at->diffInSeconds($issued->link->expires_at)));
        $this->browse('GET', self::linkPath($issued->address));

        $this->browse('POST', '/signIn/newPassword', ['password' => self::PASSWORD, 'passwordAgain' => self::PASSWORD]);

        $this->assertTrue($this->app->make(Passwords::class)->matches($person, self::PASSWORD));
        $this->assertNotContains(HookName::PasswordChanged, array_column($this->hooks->announced, 0));
        $this->travel(7201)->seconds();
        $later = $this->app->make(SignInLinks::class)->issue($person, LinkType::SetUp);
        $this->travel(7201)->seconds();
        $this->assertNull($this->app->make(SignInLinks::class)->opened(self::secretOf($later->address)), 'A set-up link runs out at its setting.');
    }

    public function test_a_set_up_link_opened_by_a_browser_a_client_sent_to_sign_in_goes_back_to_the_client_once_the_password_is_set(): void
    {
        $person = $this->people->withSignIn();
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
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::SetUp);
        $this->follow($this->browse('GET', self::linkPath($issued->address)))->assertStatus(200);

        $set = $this->browse('POST', '/signIn/newPassword', ['password' => self::PASSWORD, 'passwordAgain' => self::PASSWORD]);

        $this->assertSame('/oauth/authorize', parse_url($this->pathOf($set), PHP_URL_PATH), 'The browser goes back to the authorization address the client sent it to.');
    }

    public function test_a_set_up_link_with_no_client_to_go_back_to_signs_the_browser_in_on_the_security_page(): void
    {
        $person = $this->people->withSignIn();
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::SetUp);
        $this->follow($this->browse('GET', self::linkPath($issued->address)))->assertStatus(200);

        $set = $this->browse('POST', '/signIn/newPassword', ['password' => self::PASSWORD, 'passwordAgain' => self::PASSWORD]);

        $this->assertSame('/signIn/security', $this->pathOf($set));
        $this->assertCount(1, $this->openSessionsOf($person));
    }

    public function test_a_set_up_link_of_a_person_who_teaches_a_class_goes_on_to_set_up_a_second_factor(): void
    {
        $person = $this->people->withSignIn();
        $this->app->make(ClassTaught::class)->by($person);
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::SetUp);
        $this->follow($this->browse('GET', self::linkPath($issued->address)))->assertStatus(200);

        $set = $this->browse('POST', '/signIn/newPassword', ['password' => self::PASSWORD, 'passwordAgain' => self::PASSWORD]);

        $this->assertSame(SecondFactorPagesAddresses::FACTORS, $this->pathOf($set));
    }
}
