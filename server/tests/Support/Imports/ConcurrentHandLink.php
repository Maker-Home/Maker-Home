<?php

declare(strict_types=1);

namespace Tests\Support\Imports;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonRepository;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\Imports\ImportLink;
use App\Services\Imports\HandLinks;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Audit\Actor;
use App\Support\Refusal;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;

/**
 * A process of its own that links one source's record to one person by hand, for the test of two links
 * of one undone record at once: two of these run together against the run's database, each booting the
 * application afresh, so their writes truly meet. Started as `php -r` with the run's environment; once
 * booted it says `ready` on a line of its own and waits at the gate, a session lock the test holds, then
 * links and prints what came of it: `linked`, the refusal's code, or `databaseError` where the database
 * refused the write.
 */
final class ConcurrentHandLink
{
    /**
     * The `php -r` code that starts one link.
     *
     * @param  string  $gate  The session lock to wait at before linking.
     * @param  string  $pluginFolders  The folder the test's own plugins are placed in.
     * @param  string  $pluginId  The import source's public id.
     * @param  string  $reference  The source's id for the record.
     * @param  string  $personId  The person's public id.
     */
    public static function command(string $gate, string $pluginFolders, string $pluginId, string $reference, string $personId): string
    {
        return 'require "vendor/autoload.php"; \Tests\Support\Imports\ConcurrentHandLink::run('
            .implode(', ', array_map(static fn (string $argument): string => var_export($argument, true), [$gate, $pluginFolders, $pluginId, $reference, $personId])).');';
    }

    /**
     * Boot the application, wait at the gate and link, in a transaction of the link's own.
     *
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $pluginFolders  The folder the test's own plugins are placed in.
     * @param  string  $pluginId  The import source's public id.
     * @param  string  $reference  The source's id for the record.
     * @param  string  $personId  The person's public id.
     *
     * @throws \RuntimeException When the person or the source is not found, or the gate did not open within a minute.
     */
    public static function run(string $gate, string $pluginFolders, string $pluginId, string $reference, string $personId): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app->instance(PluginFolders::class, new PluginFolders([$pluginFolders], $app->make(LoggerInterface::class)));
        $source = $app->make(PluginRegistry::class)->find($pluginId);
        $person = $app->make(PersonRepository::class)->find($personId);
        if ($source === null || $person === null) {
            throw new \RuntimeException('The source or the person is not there.');
        }
        $links = $app->make(HandLinks::class);
        $database = $app->make(ConnectionInterface::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $actor = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'test:twoHandLinksAtOnce');
        try {
            $answer = $app->make(ActorContext::class)->actingAs($actor, static fn (): ImportLink|Refusal => $database->transaction(static fn (): ImportLink|Refusal => $links->linkPerson($source, $reference, $person)));
        } catch (QueryException) {
            fwrite(STDOUT, 'databaseError');

            return;
        }
        fwrite(STDOUT, $answer instanceof Refusal ? $answer->code->value : 'linked');
    }
}
