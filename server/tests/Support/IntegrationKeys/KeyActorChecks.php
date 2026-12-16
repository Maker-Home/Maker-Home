<?php

declare(strict_types=1);

namespace Tests\Support\IntegrationKeys;

use App\Console\Commands\Test\FrontendCredentials;
use App\Models\People\Person;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Refusal;
use Database\Fixtures\FrontendFixture;
use Database\Fixtures\PersonFixture;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;
use PragmaRX\Google2FA\Google2FA;

/**
 * What the tests of an operation a key does ask of the record it leaves (docs/design.md API-22, AUD-1): that
 * the audit trail names the key as the actor of the record's newest entry, and the frontend's own key, made
 * as a frontend is registered, to send beside a person's token, and a person whose personal token carries
 * the powers of their roles.
 */
final class KeyActorChecks
{
    /**
     * That the newest audit entry of a record names the key as its actor, and no person.
     *
     * @param  TestCase  $test  The test asking.
     * @param  string  $recordId  The record's public id.
     * @param  MadeKey  $made  The key.
     */
    public static function assertActorIsTheKey(TestCase $test, string $recordId, MadeKey $made): void
    {
        $entry = DB::table('audit_entries')->where('record_public_id', $recordId)->orderByDesc('sequence')->first();
        $test->assertNotNull($entry, $recordId);
        $test->assertSame(['integrationKey', $made->key->public_id, null], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id], $recordId);
    }

    /**
     * A frontend registered with a key of its own, and the header that sends that key beside a person's token.
     *
     * @param  Application  $app  The application.
     * @return array<string, string>
     */
    public static function frontendKey(Application $app): array
    {
        $given = FrontendCredentials::fresh();
        $app->make(FrontendFixture::class)->registered($given->clientId, $given->clientSecret, $given->frontendKey, 'https://frontend-'.bin2hex(random_bytes(4)).'.example.org/sign-in/return');

        return ['MH-Integration-Key' => $given->frontendKey];
    }

    /**
     * A person with a sign-in and an authenticator set up, so the powers of a role of theirs are live on a
     * personal token of theirs.
     *
     * @param  Application  $app  The application.
     * @param  PersonFixture  $people  Makes the person.
     *
     * @throws \LogicException When the authenticator is not set up.
     */
    public static function withFactor(Application $app, PersonFixture $people): Person
    {
        $person = $people->withSignIn();
        $factors = $app->make(SecondFactorService::class);
        $secret = $factors->newAuthenticator($person)->secret;
        if ($factors->setUpAuthenticator($person, 'Phone', $secret, $app->make(Google2FA::class)->getCurrentOtp($secret)) instanceof Refusal) {
            throw new \LogicException('The authenticator is set up.');
        }

        return $person;
    }
}
