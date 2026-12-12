<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendPasskeys;

use App\Models\People\Person;
use App\Models\SecondFactor\Passkey;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * Nobody sets up or removes another person's passkeys through the frontend (docs/design.md SEC-10, PRM-15,
 * R129): whatever the caller's relationship to the person the path names, with every reauthentication given,
 * each of the tag's operations is refused as not permitted, as an id that names nobody is, and the other
 * person's passkeys are as they were. One of another person's passkeys named under the caller's own path is
 * not found: the caller reaches the path's person, and the passkey is not theirs.
 */
final class AnotherPersonTest extends FrontendPasskeysTestCase
{
    public function test_each_operation_on_another_persons_passkeys_is_refused_whatever_the_relationship(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->people->household();
        $stranger = $this->people->withSignIn();
        $cases = [
            'a stranger' => [$this->signedInBrowser(), $stranger],
            'a guardian' => [$this->signedInBrowser(person: $payer), $minor],
            'a payer' => [$this->signedInBrowser(person: $payer), $adult],
            'another adult of the household' => [$this->signedInBrowser(person: $adult), $payer],
            'a system admin' => [$this->signedInBrowser(person: $this->systemAdmin()['person']), $stranger],
        ];

        foreach ($cases as $relationship => [$caller, $subject]) {
            $passkey = $this->passkeyOf($subject);
            $kept = $this->passkeyIdsOf($subject);
            $device = new SoftwareAuthenticator($this->frontend->origin);
            $response = $device->register($this->optionsOf($this->beginSetUp($caller)));

            $answers = [
                'beginPasskeySetUp' => $this->callOperation('POST', $this->setUpsPath($subject), headers: $caller['headers']),
                'registerPasskey' => $this->callOperation('POST', $this->passkeysPath($subject), ['setUpId' => $this->setUpIdOf($caller), 'name' => 'Their laptop', 'answer' => $response], $caller['headers']),
                'removePasskey' => $this->callOperation('DELETE', $this->passkeysPath($subject, $passkey->public_id), headers: $caller['headers']),
            ];

            foreach ($answers as $operation => $refused) {
                $this->assertRefused($refused, "{$operation}, by {$relationship}");
            }
            $this->assertSame($kept, $this->passkeyIdsOf($subject), $relationship);
        }
    }

    public function test_another_persons_passkey_named_under_the_callers_own_path_is_not_found_whatever_the_relationship(): void
    {
        ['payer' => $payer, 'minor' => $minor] = $this->people->household();
        $cases = [
            'a guardian' => [$this->signedInBrowser(person: $payer), $minor],
            'a system admin' => [$this->signedInBrowser(person: $this->systemAdmin()['person']), $this->people->withSignIn()],
        ];

        foreach ($cases as $relationship => [$caller, $subject]) {
            $passkey = $this->passkeyOf($subject);
            $kept = $this->passkeyIdsOf($subject);

            $this->assertNotFound($this->callOperation('DELETE', $this->passkeysPath($caller['person'], $passkey->public_id), headers: $caller['headers']), $relationship);
            $this->assertSame($kept, $this->passkeyIdsOf($subject), $relationship);
        }
    }

    /**
     * A person's oldest passkey, made for them at the server's address where they had none.
     *
     * @param  Person  $person  The person.
     */
    private function passkeyOf(Person $person): Passkey
    {
        return $this->factors->passkeysOf($person)[0] ?? $this->serverPasskey($person);
    }

    /**
     * The ids of a person's passkeys, the oldest first.
     *
     * @param  Person  $person  The person.
     * @return list<string>
     */
    private function passkeyIdsOf(Person $person): array
    {
        return array_map(static fn (Passkey $passkey): string => $passkey->public_id, $this->factors->passkeysOf($person));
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
