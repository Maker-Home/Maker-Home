<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendAuthenticators;

use App\Models\People\Person;
use App\Models\SecondFactor\Authenticator;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Nobody reads or changes another person's authenticator apps or recovery codes through the frontend
 * (docs/design.md SEC-10, PRM-15, R129): whatever the caller's relationship to the person the path names,
 * with every reauthentication given, each of the tag's operations is refused as not permitted, as an id that
 * names nobody is, and the other person's factors are as they were. One of another person's apps named under
 * the caller's own path is not found: the caller reaches the path's person, and the app is not theirs.
 */
final class AnotherPersonTest extends FrontendAuthenticatorsTestCase
{
    public function test_each_operation_on_another_persons_factors_is_refused_whatever_the_relationship(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->people->household();
        $stranger = $this->people->withSignIn();
        $cases = [
            'a stranger' => [$this->signedIn(), $stranger],
            'a guardian' => [$this->signedIn($payer), $minor],
            'a payer' => [$this->signedIn($payer), $adult],
            'another adult of the household' => [$this->signedIn($adult), $payer],
            'a system admin' => [$this->signedIn($this->systemAdmin()['person']), $stranger],
        ];

        foreach ($cases as $relationship => [$caller, $subject]) {
            $app = $this->appOf($subject);
            $apps = $this->appIdsOf($subject);
            $codes = $this->factors->unusedRecoveryCodes($subject);
            $begun = $this->as('POST', $this->of($caller['person'], 'authenticatorSetUps'), $caller);
            $begun->assertStatus(200);
            $body = ['setUpId' => $begun->json('setUpId'), 'name' => 'Phone', 'code' => $this->codeFor((string) $begun->json('secret'))];

            $answers = [
                'readSecondFactors' => $this->as('GET', $this->of($subject, 'secondFactors'), $caller),
                'beginAuthenticatorSetUp' => $this->as('POST', $this->of($subject, 'authenticatorSetUps'), $caller),
                'confirmAuthenticatorSetUp' => $this->as('POST', $this->of($subject, 'authenticators'), $caller, $body),
                'removeAuthenticator' => $this->as('DELETE', $this->of($subject, 'authenticators/'.$app->public_id), $caller),
                'makeRecoveryCodes' => $this->as('POST', $this->of($subject, 'recoveryCodeSets'), $caller),
            ];

            foreach ($answers as $operation => $response) {
                $this->assertRefused($response, "{$operation}, by {$relationship}");
            }
            $this->assertSame($apps, $this->appIdsOf($subject), $relationship);
            $this->assertSame($codes, $this->factors->unusedRecoveryCodes($subject), $relationship);
        }
    }

    public function test_another_persons_app_named_under_the_callers_own_path_is_not_found_whatever_the_relationship(): void
    {
        ['payer' => $payer, 'minor' => $minor] = $this->people->household();
        $admin = $this->systemAdmin()['person'];
        $cases = ['a guardian' => [$this->signedIn($payer), $minor], 'a system admin' => [$this->signedIn($admin), $this->people->withSignIn()]];

        foreach ($cases as $relationship => [$caller, $subject]) {
            $app = $this->appOf($subject);
            $apps = $this->appIdsOf($subject);

            $this->assertNotFound($this->as('DELETE', $this->of($caller['person'], 'authenticators/'.$app->public_id), $caller), $relationship);
            $this->assertSame($apps, $this->appIdsOf($subject), $relationship);
        }
    }

    /**
     * The ids of a person's apps, the oldest first.
     *
     * @param  Person  $person  The person.
     * @return list<string>
     */
    private function appIdsOf(Person $person): array
    {
        return array_map(static fn (Authenticator $app): string => $app->public_id, $this->factors->authenticatorsOf($person));
    }

    /**
     * A person's oldest app, set up for them here where they had none.
     *
     * @param  Person  $person  The person.
     */
    private function appOf(Person $person): Authenticator
    {
        $apps = $this->factors->authenticatorsOf($person);
        if ($apps === []) {
            $secret = $this->factors->newAuthenticator($person)->secret;
            $this->factors->setUpAuthenticator($person, 'Their phone', $secret, $this->codes->getCurrentOtp($secret));
            $apps = $this->factors->authenticatorsOf($person);
        }
        $this->assertNotSame([], $apps);

        return $apps[0];
    }

    /**
     * Assert an answer is refused as not permitted, in the one envelope.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @param  string  $case  Which call it was.
     */
    private function assertRefused(TestResponse $response, string $case): void
    {
        $this->assertSame(403, $response->getStatusCode(), $case);
        $this->assertSame('permissionMissing', $response->json('error.code'), $case);
    }

    /**
     * Assert an answer is not found, in the one envelope.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @param  string  $case  Which call it was.
     */
    private function assertNotFound(TestResponse $response, string $case): void
    {
        $this->assertSame(404, $response->getStatusCode(), $case);
        $this->assertSame('notFound', $response->json('error.code'), $case);
    }
}
