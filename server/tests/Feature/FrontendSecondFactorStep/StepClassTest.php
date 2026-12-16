<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecondFactorStep;

use App\Enums\Catalogue\RateLimitClass;
use App\Services\RateLimits\TrustedCallerAddress;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The calls of a sign-in on a first-party frontend that check nothing typed are counted in a class of
 * their own (docs/design.md SEC-7, SEC-63): beginning the step after the first factor, opening an emailed
 * link and asking the one-time code are counted by source in the class `signInStep`, by its own number,
 * and spend none of the sign-in class's, which holds the calls that check a guess. So a sign-in with a
 * second factor spends of the sign-in class what the server's pages spend, and the steps are still held.
 */
final class StepClassTest extends FrontendSecondFactorStepTestCase
{
    /** The browser's address the frontend states, the test's own. */
    private string $statedAddress;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->statedAddress = '2001:db8:61:'.dechex(random_int(0x1000, 0xFFFF)).'::5';
    }

    public function test_drawing_the_step_and_asking_the_code_spend_none_of_the_sign_in_class(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 1);
        $made = $this->withAuthenticator();
        $handle = $this->passwordGiven($made['person']);

        foreach ([1, 2, 3] as $drawn) {
            $this->through('POST', self::BEGIN, ['step' => 'signIn'], $handle)->assertStatus(200);
        }
        $answered = $this->through('POST', self::ANSWER, ['step' => 'signIn', 'way' => 'authenticatorCode', 'answer' => $this->nextCode($made['secret'])], $handle);
        $answered->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $signedIn = $this->handleOf($answered);
        foreach ([1, 2] as $asked) {
            $this->askCode($signedIn)->assertStatus(200);
        }
        $this->through('POST', self::ANSWER, ['step' => 'signIn', 'way' => 'authenticatorCode', 'answer' => '000000'], $signedIn)
            ->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
    }

    public function test_the_calls_that_check_nothing_are_held_to_a_number_of_their_own(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignInStep), 3);
        $made = $this->withAuthenticator();
        $handle = $this->passwordGiven($made['person']);

        $this->through('POST', self::BEGIN, ['step' => 'signIn'], $handle)->assertStatus(200);
        $this->through('POST', '/api/v1/frontendSignIns/openedLinks', ['secret' => 'a secret that opens nothing'], $handle)->assertStatus(422);
        $this->askCode($handle)->assertStatus(401);
        foreach ([
            $this->through('POST', self::BEGIN, ['step' => 'signIn'], $handle),
            $this->through('POST', '/api/v1/frontendSignIns/openedLinks', ['secret' => 'a secret that opens nothing'], $handle),
            $this->askCode($handle),
        ] as $refused) {
            $refused->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
            $this->assertNotNull($refused->headers->get('Retry-After'));
        }
        $this->through('POST', self::ANSWER, ['step' => 'signIn', 'way' => 'authenticatorCode', 'answer' => $this->nextCode($made['secret'])], $handle)
            ->assertStatus(200)->assertJsonPath('state', 'signedIn');
    }

    /**
     * Call an operation through the frontend for a browser, stating the test's own address for it.
     *
     * @param  string  $method  The method.
     * @param  string  $path  The path.
     * @param  array<string, mixed>  $body  The body.
     * @param  string  $handle  The browser's handle.
     * @return TestResponse<Response>
     */
    private function through(string $method, string $path, array $body, string $handle): TestResponse
    {
        return $this->callOperation($method, $path, $body, $this->frontend->headers($handle, [TrustedCallerAddress::STATED_ADDRESS_HEADER => $this->statedAddress]));
    }

    /**
     * Ask the one-time code for a browser, through the operation.
     *
     * @param  string  $handle  The browser's handle.
     * @return TestResponse<Response>
     */
    private function askCode(string $handle): TestResponse
    {
        $challenge = rtrim(strtr(base64_encode(hash('sha256', Str::random(64), true)), '+/', '-_'), '=');

        return $this->through('POST', '/api/v1/frontendSignIns/codes', ['redirectUri' => $this->frontend->origin.'/sign-in/return', 'codeChallenge' => $challenge], $handle);
    }
}
