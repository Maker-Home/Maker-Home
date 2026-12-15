<?php

declare(strict_types=1);

namespace Tests\Support\FirstParty;

use App\Services\IntegrationKeys\IntegrationKeyService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\RecordingHookAnnouncer;

/**
 * A world in which the only first-party frontends on file are the ones a test registers (docs/design.md
 * API-13): the run's other tests share the database and keep their marked keys, so every live frontend's
 * key is revoked inside a transaction, its hook announced to nobody, the test's frontends are made, and
 * what the test does is done, before the transaction is rolled back. What is done must be read before
 * that, as a notice the recording notifier kept, an answer, or a printed line.
 */
final readonly class OnlyFrontends
{
    /**
     * @param  Application  $app  The test's application.
     */
    public function __construct(private Application $app) {}

    /**
     * Do something among the frontends a test registers, and none other.
     *
     * @template T
     *
     * @param  \Closure(): void  $frontends  Registers the test's frontends, or none.
     * @param  \Closure(): T  $then  What is done among them.
     * @return T What it gave.
     */
    public function among(\Closure $frontends, \Closure $then): mixed
    {
        // The other tests' keys are revoked with their hooks kept aside, so the test's own queue holds what
        // the test does and nothing more, however many keys the run's other tests left.
        $keys = $this->app->make(IntegrationKeyService::class, ['hooks' => new RecordingHookAnnouncer($this->app->make(ConnectionInterface::class))]);
        DB::beginTransaction();
        try {
            foreach ($keys->liveFrontendKeys() as $key) {
                if ($key->client_id !== null) {
                    $keys->revoke($key);
                }
            }
            $frontends();

            return $then();
        } finally {
            DB::rollBack();
        }
    }
}
