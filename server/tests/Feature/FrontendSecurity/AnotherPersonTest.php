<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecurity;

use App\Enums\SignInPages\PasswordCheck;
use App\Services\SignInPages\Passwords;

/**
 * Nobody changes another person's password or sign-in address through the frontend (docs/design.md
 * SEC-10, PRM-15, R129): whatever the caller's relationship to the person the path names, and with a
 * reauthentication asked for that very path, each change is refused as not permitted, exactly as an id that names
 * nobody is, and nothing is changed, sent or kept.
 */
final class AnotherPersonTest extends FrontendSecurityTestCase
{
    public function test_a_change_of_another_persons_password_or_address_is_refused_whatever_the_relationship(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->people->household();
        $stranger = $this->people->withSignIn();
        $cases = [
            'a stranger' => [$this->throughFrontend(), $stranger],
            'a guardian' => [$this->throughFrontend($payer), $minor],
            'a payer' => [$this->throughFrontend($payer), $adult],
            'another adult of the household' => [$this->throughFrontend($adult), $payer],
            'a system admin' => [$this->throughFrontend($this->systemAdmin()['person']), $stranger],
        ];

        foreach ($cases as $relationship => [$browser, $subject]) {
            $this->givePassword($subject, self::PASSWORD);
            $this->proven($browser['session'], 'changeOwnPassword', $subject);
            $this->proven($browser['session'], 'requestOwnSignInAddressChange', $subject);

            $password = $this->callOperation('PUT', $this->pathOf($subject, 'password'), ['password' => 'a password nobody else may set'], $browser['headers']);
            $address = $this->callOperation('POST', $this->pathOf($subject, 'ownSignInAddressChanges'), ['address' => 'taken-over@example.org'], $browser['headers']);

            $this->assertRefused($password);
            $this->assertRefused($address);
            $this->assertSame(PasswordCheck::Right, $this->app->make(Passwords::class)->check($subject, self::PASSWORD), $relationship);
        }
        $this->assertSame(0, $this->waitingJobs(), 'No link was sent for anyone.');
        $this->workQueue();
        $this->assertSame([], $this->notifier->sent);
    }

    public function test_an_id_that_names_nobody_is_answered_exactly_as_another_persons(): void
    {
        $browser = $this->throughFrontend();
        $other = $this->people->withSignIn();
        $nobody = '/api/v1/people/'.str_repeat('a', strlen($other->public_id));

        $hidden = $this->callOperation('GET', $this->pathOf($other, 'signInSecurity'), headers: $browser['headers']);
        $missing = $this->callOperation('GET', $nobody.'/signInSecurity', headers: $browser['headers']);

        $this->assertRefused($hidden);
        $this->assertRefused($missing);
        $this->assertSame($missing->json('error'), $hidden->json('error'));
    }
}
