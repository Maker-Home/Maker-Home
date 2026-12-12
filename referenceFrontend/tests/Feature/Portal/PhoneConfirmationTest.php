<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Notifications\BeginPhoneConfirmation;
use App\Http\Middleware\RespondToModal;
use Illuminate\Session\Store;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * Confirming the phone number by a code texted to it before agreeing to texts (docs/design.md MSG-9,
 * D230), with the client faked: the first step with the number and Continue, which asks for a code with
 * the key its page drew; a number confirmed already going straight to the wording; the code's step, its
 * right and wrong answers in the server's words, and "Send a new code"; the code kept nowhere; each step
 * drawn at the form's one address, so a modal opened there draws the next step in itself; and the steps
 * forgotten once the person agrees, or when the API no longer holds the number as confirmed.
 */
final class PhoneConfirmationTest extends PortalTestCase
{
    /** The version tag of the consent as {@see consent()} gives it, which a form drawn from it sends back. */
    private const string CONSENT_TAG = '"r6b8f03b62e9efa03c4b20975c49f6e46"';

    /** A code as the person types it. */
    private const string CODE = '482 913';

    /** The form's one address. */
    private const string PAGE = '/portal/notifications/texts';

    /**
     * The member's path at the API.
     */
    private function person(): string
    {
        return '/api/v1/people/'.$this->personId;
    }

    /**
     * Sign in a member whose own record the API answers on every read.
     *
     * @param  array<string, mixed>  $fields  Fields of their record in place of the defaults.
     */
    private function signInReadEveryTime(array $fields = []): void
    {
        $this->signInAsMember($fields);
        $this->api->fallback('GET', $this->person(), 200, self::personResponse($this->personId, $fields));
    }

    /**
     * Where confirming the number stands, as the API answers it.
     *
     * @param  bool  $confirmed  Whether the number is confirmed.
     * @return array<string, mixed>
     */
    private static function confirmation(bool $confirmed): array
    {
        return ['phone' => '+15555550100', 'confirmed' => $confirmed, 'codeExpiresAt' => $confirmed ? null : A::MOMENT];
    }

    /**
     * The person's consent to texts, not given.
     *
     * @return array<string, mixed>
     */
    private static function consent(): array
    {
        return ['etag' => '"r6b8f03b62e9efa03c4b20975c49f6e46"', 'wording' => 'Texts about your own business only.', 'wordingVersion' => '0123456789abcdef', 'consented' => false,
            'phone' => null, 'consentedWordingVersion' => null, 'place' => null, 'givenAt' => null, 'mayBeTexted' => false];
    }

    /**
     * The idempotency key the page's form that asks for a code carries.
     *
     * @param  string  $html  The page.
     */
    private function keyOf(string $html): string
    {
        $this->assertSame(1, preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', $html, $found));

        return $found[1] ?? '';
    }

    /**
     * The browser's session as the frontend keeps it.
     */
    private function browserSession(): Store
    {
        $session = $this->app->make('session.store');
        $this->assertInstanceOf(Store::class, $session);

        return $session;
    }

    /**
     * Ask for a code from the first step, which the API texts.
     */
    private function askForACode(): void
    {
        $this->api->respond('POST', $this->person().'/phoneConfirmations', 202, self::confirmation(false));
        $key = $this->keyOf((string) $this->get(self::PAGE)->getContent());
        $this->post('/portal/notifications/texts/confirmations', ['idempotencyKey' => $key])->assertRedirect(self::PAGE);
    }

    public function test_the_first_step_shows_the_number_and_continue_and_reads_nothing_but_the_person(): void
    {
        $this->signInAsMember();

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSee('data-testid="beginPhoneConfirmationForm"', false)->assertSeeText('Texts go to +15555550100.')
            ->assertSeeText('We text a code to this number to confirm it is yours.')->assertSee('Continue')->assertSee('data-mh-modal-stays', false)
            ->assertDontSee('I agree to texts')->assertDontSee('name="code"', false);
        $this->assertCount(0, $this->api->callsTo('GET', $this->person().'/textConsent'));
        $this->assertCount(0, $this->api->callsTo('POST', $this->person().'/phoneConfirmations'));
    }

    public function test_continue_asks_for_a_code_with_the_pages_key_and_the_page_then_asks_for_it(): void
    {
        $this->signInReadEveryTime();
        $this->api->respond('POST', $this->person().'/phoneConfirmations', 202, ['phone' => '+1 555 555 0100', 'confirmed' => false, 'codeExpiresAt' => A::MOMENT]);
        $key = $this->keyOf((string) $this->get(self::PAGE)->getContent());

        $this->post('/portal/notifications/texts/confirmations', ['idempotencyKey' => $key])->assertStatus(303)->assertRedirect(self::PAGE);

        $this->assertSame($key, $this->api->callsTo('POST', $this->person().'/phoneConfirmations')[0]['headers']['Idempotency-Key'] ?? null);
        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="answerPhoneConfirmationForm"', false)
            ->assertSeeText('Confirm your phone number')->assertSeeText('We texted a code to +1 555 555 0100.')
            ->assertSee('name="code" value=""', false)->assertSee('autocomplete="one-time-code"', false)->assertSee('Confirm')
            ->assertSee('data-testid="phoneCodeAgainForm"', false)->assertSee('Send a new code')->assertSee('data-mh-modal-stays', false)
            ->assertDontSee('I agree to texts');
        $this->assertCount(0, $this->api->callsTo('GET', $this->person().'/textConsent'));
    }

    public function test_a_number_confirmed_already_goes_straight_to_the_wording(): void
    {
        $this->signInReadEveryTime();
        $this->api->respond('POST', $this->person().'/phoneConfirmations', 202, self::confirmation(true));
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent());

        $this->post('/portal/notifications/texts/confirmations', ['idempotencyKey' => str_repeat('b', 32)])->assertRedirect(self::PAGE);

        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="textConsentForm"', false)->assertSeeText('Texts about your own business only.')
            ->assertSee('I agree to texts')->assertSee('name="wordingVersion" value="0123456789abcdef"', false)->assertDontSee('name="code"', false);
    }

    public function test_the_right_code_is_sent_as_the_body_and_goes_on_to_the_wording(): void
    {
        $this->signInReadEveryTime();
        $this->askForACode();
        $this->api->respond('POST', $this->person().'/phoneConfirmations/answer', 200, self::confirmation(true));
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent());

        $this->post('/portal/notifications/texts/confirmations/answers', ['code' => self::CODE])->assertStatus(303)->assertRedirect(self::PAGE);

        $call = $this->api->callsTo('POST', $this->person().'/phoneConfirmations/answer')[0];
        $this->assertSame(['code' => self::CODE], $call['body']);
        $this->get(self::PAGE)->assertOk()->assertSeeText('Phone confirmed')->assertSee('I agree to texts');
    }

    public function test_a_wrong_code_comes_back_to_its_step_in_the_servers_words_and_is_kept_nowhere(): void
    {
        $this->signInReadEveryTime();
        $this->askForACode();
        $this->api->respond('POST', $this->person().'/phoneConfirmations/answer', 422, A::refusal('phoneCodeWrong', 'That code is not the one we texted. Check it and try again.'));

        $this->post('/portal/notifications/texts/confirmations/answers', ['code' => self::CODE])->assertRedirect(self::PAGE);

        $this->assertArrayNotHasKey('code', (array) $this->browserSession()->getOldInput());
        $page = $this->get(self::PAGE)->assertOk()->assertSeeText('That code is not the one we texted. Check it and try again.')
            ->assertSee('data-mh-modal-refusal', false)->assertSee('name="code" value=""', false);
        $page->assertDontSee(self::CODE);
        $this->assertStringNotContainsString(self::CODE, (string) json_encode($this->browserSession()->all()));
    }

    public function test_a_code_that_ran_out_says_so_and_a_new_code_is_asked_for_with_a_sentence(): void
    {
        $this->signInReadEveryTime();
        $this->askForACode();
        $this->api->respond('POST', $this->person().'/phoneConfirmations/answer', 409, A::refusal('phoneCodeRanOut', 'That code ran out. Ask for a new one.'));
        $this->post('/portal/notifications/texts/confirmations/answers', ['code' => self::CODE])->assertRedirect(self::PAGE);
        $refused = $this->get(self::PAGE)->assertOk()->assertSeeText('That code ran out. Ask for a new one.');
        $key = $this->keyOf((string) $refused->getContent());
        $this->api->respond('POST', $this->person().'/phoneConfirmations', 202, self::confirmation(false));

        $this->post('/portal/notifications/texts/confirmations', ['idempotencyKey' => $key, 'again' => '1'])->assertRedirect(self::PAGE);

        $this->assertCount(2, $this->api->callsTo('POST', $this->person().'/phoneConfirmations'));
        $this->get(self::PAGE)->assertOk()->assertSeeText(BeginPhoneConfirmation::SENT_AGAIN)->assertSee('data-testid="answerPhoneConfirmationForm"', false)
            ->assertDontSee('That code ran out.');
    }

    public function test_a_refused_ask_for_a_code_comes_back_to_the_first_step_in_the_servers_words(): void
    {
        $this->signInReadEveryTime();
        $this->api->respond('POST', $this->person().'/phoneConfirmations', 429, A::refusal('overLimit', 'Too many codes were asked for. Try again later.'));

        $this->post('/portal/notifications/texts/confirmations', ['idempotencyKey' => str_repeat('c', 32)])->assertRedirect(self::PAGE);

        $this->get(self::PAGE)->assertOk()->assertSeeText('Too many codes were asked for. Try again later.')
            ->assertSee('data-testid="beginPhoneConfirmationForm"', false);
    }

    public function test_from_a_modal_each_step_leads_back_to_the_forms_one_address(): void
    {
        $this->signInReadEveryTime();
        $this->api->respond('POST', $this->person().'/phoneConfirmations', 202, self::confirmation(false));
        $this->api->respond('POST', $this->person().'/phoneConfirmations/answer', 200, self::confirmation(true));
        $go = 'http://localhost'.self::PAGE;

        $this->post('/portal/notifications/texts/confirmations', ['idempotencyKey' => str_repeat('d', 32)], [RespondToModal::HEADER => '1'])
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $go);
        $this->post('/portal/notifications/texts/confirmations/answers', ['code' => self::CODE], [RespondToModal::HEADER => '1'])
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $go);
    }

    public function test_agreeing_forgets_the_steps_so_the_form_starts_again(): void
    {
        $this->signInReadEveryTime();
        $this->api->respond('POST', $this->person().'/phoneConfirmations', 202, self::confirmation(true));
        $this->post('/portal/notifications/texts/confirmations', ['idempotencyKey' => str_repeat('e', 32)])->assertRedirect(self::PAGE);
        $this->api->respond('PUT', $this->person().'/textConsent', 200, ['etag' => '"r73987fa3febe656f348225d99f902d44"', ...self::consent(), 'consented' => true, 'phone' => '+15555550100', 'mayBeTexted' => true]);

        $this->put(self::PAGE, ['phone' => '+15555550100', 'wordingVersion' => '0123456789abcdef', 'etag' => self::CONSENT_TAG])->assertRedirect('/portal/notifications');

        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="beginPhoneConfirmationForm"', false)->assertDontSee('I agree to texts');
    }

    public function test_a_number_the_api_no_longer_holds_as_confirmed_starts_again_at_the_first_step(): void
    {
        $this->signInReadEveryTime();
        $this->api->respond('POST', $this->person().'/phoneConfirmations', 202, self::confirmation(true));
        $this->post('/portal/notifications/texts/confirmations', ['idempotencyKey' => str_repeat('f', 32)])->assertRedirect(self::PAGE);
        $this->api->respond('PUT', $this->person().'/textConsent', 422, A::refusal('phoneNotConfirmed', 'Confirm your phone number first, from the code we text to it.'));

        $this->put(self::PAGE, ['phone' => '+15555550100', 'wordingVersion' => '0123456789abcdef', 'etag' => self::CONSENT_TAG])->assertRedirect(self::PAGE);

        $this->get(self::PAGE)->assertOk()->assertSeeText('Confirm your phone number first, from the code we text to it.')
            ->assertSee('data-testid="beginPhoneConfirmationForm"', false)->assertDontSee('I agree to texts');
    }
}
