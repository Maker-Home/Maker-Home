<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendReauthentication;

use App\Support\SignInPages\SignInPagesSettings;

/**
 * Wrong passwords given for a reauthentication through a first-party frontend (docs/design.md SEC-20, R97):
 * each is counted before it is checked and stays counted when the call is refused, since the operation
 * keeps its own transactions; past the number a short wait runs, with its seconds, and while it runs even
 * the right password is not checked. The password in use is counted the same way.
 */
final class WrongPasswordsTest extends FrontendReauthenticationTestCase
{
    public function test_a_wrong_password_is_named_by_its_field_stays_counted_and_past_the_number_a_wait_holds_the_right_one_too(): void
    {
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING, 1);
        $browser = $this->browser();
        $reauthenticationId = (string) $this->begin($browser)->json('id');
        $path = "/frontendReauthentications/{$reauthenticationId}/answers";

        $first = $this->dialog($browser, $path, ['way' => 'password', 'answer' => 'not the password at all']);
        $second = $this->dialog($browser, $path, ['way' => 'password', 'answer' => 'not the password either']);
        $held = $this->dialog($browser, $path, ['way' => 'password', 'answer' => self::PASSWORD]);

        $first->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields.answer', 'That is not your password.');
        $second->assertStatus(400);
        $held->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertGreaterThan(0, (int) $held->headers->get('Retry-After'), 'The wait says its seconds.');
        $this->assertSame(['answer'], array_keys((array) $held->json('error.fields')));
        $this->assertNull($this->reauthentication($reauthenticationId)->given_at);
    }

    public function test_the_password_in_use_is_counted_as_a_password_and_named_by_its_own_field(): void
    {
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING, 1);
        $browser = $this->browser(secondFactor: true);
        $codes = $this->recoveryCodes($browser['person']);
        $reauthenticationId = (string) $this->begin($browser, 'changeOwnPassword', ['personId' => $browser['person']->public_id])->json('id');
        $path = "/frontendReauthentications/{$reauthenticationId}/answers";

        $none = $this->dialog($browser, $path, ['way' => 'recoveryCode', 'answer' => $codes[0]]);
        $wrong = $this->dialog($browser, $path, ['way' => 'recoveryCode', 'answer' => $codes[0], 'passwordInUse' => 'not the password at all']);
        $this->dialog($browser, $path, ['way' => 'recoveryCode', 'answer' => $codes[0], 'passwordInUse' => 'not it again']);
        $held = $this->dialog($browser, $path, ['way' => 'recoveryCode', 'answer' => $codes[0], 'passwordInUse' => self::PASSWORD]);
        $this->travel((int) $held->headers->get('Retry-After') + 1)->seconds();
        $given = $this->dialog($browser, $path, ['way' => 'recoveryCode', 'answer' => $codes[0], 'passwordInUse' => self::PASSWORD]);

        $none->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['passwordInUse']]]);
        $wrong->assertStatus(400)->assertJsonPath('error.fields.passwordInUse', 'That is not your password.');
        $held->assertStatus(429)->assertJsonStructure(['error' => ['fields' => ['passwordInUse']]]);
        $this->assertNotNull($held->headers->get('Retry-After'));
        $this->assertSame(204, $given->getStatusCode(), 'The recovery code was never checked while the password in use was refused, so it still works.');
    }
}
