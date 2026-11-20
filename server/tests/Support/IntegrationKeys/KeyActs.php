<?php

declare(strict_types=1);

namespace Tests\Support\IntegrationKeys;

use App\Console\Commands\Test\FrontendCredentials;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Refusal;
use Database\Fixtures\FrontendFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

/**
 * What the tests of an operation an integration key does share (docs/design.md API-22, AUD-1): that a
 * record's newest audit entry names the key as its actor, a person with a second factor set up, whose
 * personal token carries their role's powers, the headers of the frontend's key beside a person's token,
 * and an act tried while a key's column is not there yet, inside a transaction taken back
 * after.
 */
trait KeyActs
{
    /**
     * That the newest audit entry of a record names the key as its actor, and no person.
     *
     * @param  string  $recordId  The record's public id.
     * @param  MadeKey  $made  The key.
     */
    protected function assertActorIsTheKey(string $recordId, MadeKey $made): void
    {
        $entry = DB::table('audit_entries')->where('record_public_id', $recordId)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry, $recordId);
        $this->assertSame(['integrationKey', $made->key->public_id, null], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id], $recordId);
    }

    /**
     * A person with a sign-in and an authenticator set up, so a personal token of theirs carries the
     * powers of their roles.
     */
    protected function personWithFactor(): Person
    {
        $person = $this->people->withSignIn();
        $factors = $this->app->make(SecondFactorService::class);
        $secret = $factors->newAuthenticator($person)->secret;
        $this->assertNotInstanceOf(Refusal::class, $factors->setUpAuthenticator($person, 'Phone', $secret, $this->app->make(Google2FA::class)->getCurrentOtp($secret)));

        return $person;
    }

    /**
     * The headers of a call by the frontend's key beside a person's token.
     *
     * @param  array<string, string>  $as  The person's headers.
     * @return array<string, string>
     */
    protected function besideFrontendKey(array $as): array
    {
        $given = FrontendCredentials::fresh();
        $this->app->make(FrontendFixture::class)->registered($given->clientId, $given->clientSecret, $given->frontendKey, 'https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return');

        return [...$as, 'MH-Integration-Key' => $given->frontendKey];
    }

    /**
     * Run some calls while a key's column is not there: dropped in a migration's window, inside a
     * transaction taken back after, with the columns asked about afresh.
     *
     * @param  string  $table  The table.
     * @param  string  $column  The key's column.
     * @param  callable(): void  $calls  The calls.
     */
    protected function whileColumnPending(string $table, string $column, callable $calls): void
    {
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function () use ($table, $column): void {
                DB::statement("ALTER TABLE {$table} DROP COLUMN {$column}");
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));
            $calls();
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(KeyColumns::class);
        }
    }
}
