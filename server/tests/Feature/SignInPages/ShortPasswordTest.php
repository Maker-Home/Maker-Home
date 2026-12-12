<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Enums\RateLimits\SecurityEventType;
use App\Http\Controllers\SignIn\SignInPageController;
use App\Models\People\Person;
use App\Models\SignIn\Reauthentication;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SignInPages\PasswordChecks;
use App\Services\SignInPages\Passwords;
use App\Support\ActedBy;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\SignInPages\SignInPagesSettings;
use Database\Fixtures\SecondFactorPagesFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A password shorter than the account asks now (docs/design.md SEC-20, R28, R99): with the least
 * length alone set above the one beside a second factor, a password chosen beside a second factor that
 * is then reset or removed signs nobody in, proves nothing on the reauthentication's page or the security
 * page, and is not counted as a wrong password; the page says so and offers the reset link. An emailed
 * link still signs the person in, and a new password long enough works. With the lengths as they start,
 * nothing changes.
 */
final class ShortPasswordTest extends SignInPagesTestCase
{
    /** A password long enough beside a second factor and too short alone, once the lengths are set apart. */
    private const string SHORT = 'ten chars!';

    public function test_after_a_reset_the_right_short_password_signs_nobody_in_and_a_link_and_a_new_password_do(): void
    {
        $this->setLengthsApart();
        $person = $this->withSecondFactorThen(fn (Person $person): mixed => $this->app->make(SecondFactorService::class)->reset($person, ActedBy::person($this->people->person())));
        $address = $this->addressOf($person);

        $refused = $this->signInWithPassword($address, self::SHORT);

        $this->assertSame('/signIn', $this->pathOf($refused));
        $this->follow($refused)->assertSee(PasswordChecks::TOO_SHORT)->assertSee('Get a link to choose a new password');
        $this->assertSame([], $this->openSessionsOf($person));
        $this->assertSame(0, (int) DB::table('security_events')->where('type', SecurityEventType::WrongPassword->value)->where('subject', $this->browserAddress)->sum('count'), 'It is not counted as a wrong password.');

        $this->browse('POST', '/signIn/reset', ['address' => $address]);
        $this->workQueue();
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::RESET_LINK, $address));
        $longer = 'a password long enough now';
        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/newPassword', ['password' => $longer, 'passwordAgain' => $longer])));

        $this->cookie = null;
        $this->assertSame('/signIn/security', $this->pathOf($this->signInWithPassword($address, $longer)));
    }

    public function test_after_the_last_factor_is_removed_the_short_password_proves_nothing_on_the_security_page_or_a_reauthentication(): void
    {
        $this->setLengthsApart();
        $person = $this->withSecondFactorThen(function (Person $person): void {
            $factors = $this->app->make(SecondFactorService::class);
            foreach ($factors->authenticatorsOf($person) as $authenticator) {
                $factors->removeAuthenticator($authenticator);
            }
        });
        $address = $this->addressOf($person);
        $this->browse('POST', '/signIn/link', ['address' => $address]);
        $this->workQueue();
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SIGN_IN_LINK, $address));
        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/emailedLink')), 'An emailed link signs them in.');
        $this->browse('GET', '/signIn/security')->assertStatus(200);

        $changed = $this->browse('POST', '/signIn/security/password', ['currentPassword' => self::SHORT, 'password' => 'chosen with a short reauthentication', 'passwordAgain' => 'chosen with a short reauthentication']);

        $this->assertTrue($this->sessionFlashedTooShort($changed));
        $this->follow($changed)->assertSee(PasswordChecks::TOO_SHORT);
        $this->assertFalse($this->app->make(Passwords::class)->matches($person, 'chosen with a short reauthentication'));

        $reauthenticationId = $this->reauthenticationAskedFor($this->browserToken($this->openSessionsOf($person)[0]));
        $refused = $this->browse('POST', '/signIn/reauthentication/'.$reauthenticationId.'/password', ['password' => self::SHORT]);
        $this->assertSame('/signIn/reauthentication/'.$reauthenticationId, $this->pathOf($refused));
        $this->follow($refused)->assertSee(PasswordChecks::TOO_SHORT);
        $this->assertNull((new Reauthentication)->newQuery()->where('public_id', $reauthenticationId)->firstOrFail()->given_at, 'The short password proves nothing.');
    }

    public function test_with_the_lengths_as_they_start_the_same_password_still_signs_in_after_a_reset(): void
    {
        $person = $this->withSecondFactorThen(fn (Person $person): mixed => $this->app->make(SecondFactorService::class)->reset($person, ActedBy::person($this->people->person())));

        $this->assertSame('/signIn/security', $this->pathOf($this->signInWithPassword($this->addressOf($person), self::SHORT)));
    }

    /**
     * Set the least length alone above the one beside a second factor.
     */
    private function setLengthsApart(): void
    {
        $this->settings->set(SignInPagesSettings::PASSWORD_LEAST_LENGTH, 15);
        $this->settings->set(SignInPagesSettings::PASSWORD_LEAST_LENGTH_WITH_SECOND_FACTOR, 8);
    }

    /**
     * A person who chose the short password beside an authenticator app, and then lost the app.
     *
     * @param  \Closure(Person): mixed  $lose  How the app goes.
     */
    private function withSecondFactorThen(\Closure $lose): Person
    {
        $person = $this->app->make(SecondFactorPagesFixture::class)->withAuthenticator(self::PASSWORD)['person'];
        $this->givePassword($person, self::SHORT);
        $lose($person);

        return $person;
    }

    /**
     * Whether the answer flashed the word that a password was too short.
     *
     * @param  TestResponse<Response>  $response  The answer.
     */
    private function sessionFlashedTooShort(TestResponse $response): bool
    {
        return $response->getStatusCode() === 303 && data_get($this->sessionValues(), SignInPageController::TOO_SHORT_KEY) === true;
    }
}
