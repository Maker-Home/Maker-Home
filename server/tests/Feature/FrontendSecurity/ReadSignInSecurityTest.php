<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecurity;

use App\Contracts\People\SignInAddressRepository;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInAddressUndos;
use App\Support\SignInPages\SignInPagesSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * The operation readSignInSecurity (docs/design.md SEC-20, MEM-21, R99, R241): a person signed in through
 * a first-party frontend reads their sign-in address, whether they have a password, the lengths a new one
 * is held to, and until when a further change of their own address waits, as the server's security page
 * shows them; the answer is not to be stored. Nobody else's is answered, whatever the caller's
 * relationship to them, and a call that does not come through the frontend is refused.
 */
final class ReadSignInSecurityTest extends FrontendSecurityTestCase
{
    public function test_a_person_reads_their_address_their_password_and_the_lengths_a_new_one_is_held_to(): void
    {
        $this->settings->set(SignInPagesSettings::PASSWORD_LEAST_LENGTH_WITH_SECOND_FACTOR, 11);
        $browser = $this->throughFrontend();

        $response = $this->callOperation('GET', $this->pathOf($browser['person'], 'signInSecurity'), headers: $browser['headers']);

        $response->assertStatus(200);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame([
            'signInAddress' => $this->app->make(SignInAddressRepository::class)->findForPerson($browser['person'])?->value,
            'hasPassword' => true,
            'minPasswordLength' => 11,
            'suggestedPasswordLength' => Passwords::SUGGESTED_LENGTH,
            'signInAddressChangeWaitsUntil' => null,
        ], ApiTestCase::withoutTags($response->json()));
        $this->assertStringStartsWith('signin-', (string) $response->json('signInAddress'));
    }

    public function test_a_person_whose_password_was_forgotten_reads_that_they_have_none_and_a_long_least_length_suggests_nothing(): void
    {
        $this->settings->set(SignInPagesSettings::PASSWORD_LEAST_LENGTH_WITH_SECOND_FACTOR, Passwords::SUGGESTED_LENGTH + 1);
        $browser = $this->throughFrontend();
        DB::transaction(function () use ($browser): void {
            $this->app->make(Passwords::class)->forget($browser['person']);
        });

        $response = $this->callOperation('GET', $this->pathOf($browser['person'], 'signInSecurity'), headers: $browser['headers']);

        $response->assertStatus(200)->assertJsonPath('hasPassword', false)->assertJsonPath('minPasswordLength', Passwords::SUGGESTED_LENGTH + 1)->assertJsonPath('suggestedPasswordLength', null);
    }

    public function test_while_the_undo_of_an_own_change_can_be_pressed_the_answer_says_until_when_a_further_one_waits(): void
    {
        $this->settings->set(SignInPagesSettings::SIGN_IN_ADDRESS_UNDO_SECONDS, 3_600);
        $browser = $this->throughFrontend();
        $changedAt = CarbonImmutable::now()->utc()->addMinute()->startOfSecond();
        $this->travelTo($changedAt);
        $addresses = $this->app->make(SignInAddressRepository::class);
        DB::transaction(function () use ($addresses, $browser): void {
            $addresses->changeOwnAddress($browser['person'], 'moved-'.bin2hex(random_bytes(4)).'@example.org', $browser['session']->publicId());
        });
        $until = $this->app->make(SignInAddressUndos::class)->ownChangeHeldUntil($browser['person']);
        $this->assertNotNull($until);
        $this->assertTrue($changedAt->addSeconds(3_600)->equalTo($until), 'With no undo link sent yet, the change waits the undo\'s time from the change.');

        $response = $this->callOperation('GET', $this->pathOf($browser['person'], 'signInSecurity'), headers: $browser['headers']);

        $response->assertStatus(200);
        $answered = $response->json('signInAddressChangeWaitsUntil');
        $this->assertIsString($answered);
        $this->assertSame($until->utc()->format('Y-m-d H:i:s'), CarbonImmutable::parse($answered)->utc()->format('Y-m-d H:i:s'));
        $this->assertTrue($until->isFuture());
    }

    public function test_another_persons_security_is_refused_whatever_the_relationship(): void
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
            $response = $this->callOperation('GET', $this->pathOf($subject, 'signInSecurity'), headers: $browser['headers']);

            $this->assertRefused($response);
            $this->assertStringNotContainsString('signin-', (string) $response->getContent(), $relationship);
        }
    }

    public function test_an_undeclared_query_field_is_refused(): void
    {
        $browser = $this->throughFrontend();

        $this->callOperation('GET', $this->pathOf($browser['person'], 'signInSecurity').'?soon=1', headers: $browser['headers'])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    public function test_the_persons_own_token_without_the_frontend_is_refused_for_the_mark(): void
    {
        $signedIn = $this->callers->signedIn();

        $this->callOperation('GET', $this->pathOf($signedIn['person'], 'signInSecurity'), headers: $signedIn['headers'])
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.signIn.pass');
    }
}
