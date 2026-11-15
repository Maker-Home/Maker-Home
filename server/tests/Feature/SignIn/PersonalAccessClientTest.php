<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Models\SignIn\Client;
use App\Services\SignIn\ClientService;
use Illuminate\Support\Facades\DB;

/**
 * The client personal tokens and links' tokens are issued through (docs/design.md API-18, API-19): it is
 * made once, and once it is there it is found with no lock, so an exchange or a personal token made inside
 * a caller's transaction holds nothing wider than its own records, and never waits on another.
 */
final class PersonalAccessClientTest extends SignInTestCase
{
    /** The named lock that is taken only to make the client. */
    private const string LOCK = 'signIn.personalAccessClient';

    public function test_the_client_there_is_found_while_another_holds_the_lock_that_makes_it(): void
    {
        $clients = $this->app->make(ClientService::class);
        $made = DB::transaction(static fn (): Client => $clients->personalAccessClient());
        $holder = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $holder->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([self::LOCK]);

        try {
            $found = DB::transaction(static fn (): Client => $clients->personalAccessClient());
        } finally {
            $holder->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([self::LOCK]);
        }

        $this->assertTrue($found->is($made));
    }
}
