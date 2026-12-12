<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Notifications\NotificationWordings;
use App\Support\Audit\Actor;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\Wording;
use App\Support\Refusal;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;

/**
 * A process of its own that saves the short version of one notification, for the test of two first saves
 * of one version at once: two of these run together against the run's database, each booting the
 * application afresh, so their writes truly meet. Started as `php -r` with the run's environment; once
 * booted it says `ready` on a line of its own and waits at the gate, a session lock the test holds, then
 * saves in a transaction of its own, as an operation does, and prints what came of it: `changed`, the
 * refusal's code, or `databaseError` where the database refused the write.
 */
final class ConcurrentWordingSave
{
    /**
     * The `php -r` code that starts one save.
     *
     * @param  string  $gate  The session lock to wait at before saving.
     * @param  string  $notificationKey  The notification's key in the catalogue.
     * @param  string  $body  The short version's body.
     */
    public static function command(string $gate, string $notificationKey, string $body): string
    {
        return 'require "vendor/autoload.php"; \Tests\Support\Notifications\ConcurrentWordingSave::run('
            .implode(', ', array_map(static fn (string $argument): string => var_export($argument, true), [$gate, $notificationKey, $body])).');';
    }

    /**
     * Boot the application, wait at the gate and save.
     *
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $notificationKey  The notification's key in the catalogue.
     * @param  string  $body  The short version's body.
     *
     * @throws \RuntimeException When the notification is not in the catalogue, or the gate did not open within a minute.
     */
    public static function run(string $gate, string $notificationKey, string $body): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $entry = $app->make(NotificationCatalogue::class)->find($notificationKey) ?? throw new \RuntimeException('The notification is not in the catalogue.');
        $wordings = $app->make(NotificationWordings::class);
        $database = $app->make(ConnectionInterface::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $actor = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'test:twoFirstWordingSaves');
        try {
            $result = $app->make(ActorContext::class)->actingAs($actor, static fn (): true|Refusal => $database->transaction(static fn (): true|Refusal => $wordings->change($entry, [Wording::short($body)], null)));
        } catch (QueryException) {
            fwrite(STDOUT, 'databaseError');

            return;
        }
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value : 'changed');
    }
}
