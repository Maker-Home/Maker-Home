<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\Notifications\ChatAccounts;
use App\Contracts\People\PersonRepository;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\Notifications\LinkedBy;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Audit\Actor;
use App\Support\Refusal;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;

/**
 * A process of its own that ties one chat account to one person by hand, for the test of two ties of a
 * free account at once: two of these run together against the run's database, each booting the
 * application afresh, so their writes truly meet. Started as `php -r` with the run's environment; once
 * booted it says `ready` on a line of its own and waits at the gate, a session lock the test holds, then
 * ties and prints what came of it: `tied`, the refusal's code, or `databaseError` where the database
 * refused the write.
 */
final class ConcurrentChatTie
{
    /**
     * The `php -r` code that starts one tie.
     *
     * @param  string  $gate  The session lock to wait at before tying.
     * @param  string  $pluginFolders  The folder the test's own plugins are placed in.
     * @param  string  $pluginId  The chat transport's public id.
     * @param  string  $personId  The person's public id.
     * @param  string  $account  The account to tie.
     */
    public static function command(string $gate, string $pluginFolders, string $pluginId, string $personId, string $account): string
    {
        return 'require "vendor/autoload.php"; \Tests\Support\Notifications\ConcurrentChatTie::run('
            .implode(', ', array_map(static fn (string $argument): string => var_export($argument, true), [$gate, $pluginFolders, $pluginId, $personId, $account])).');';
    }

    /**
     * Boot the application, wait at the gate and tie.
     *
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $pluginFolders  The folder the test's own plugins are placed in.
     * @param  string  $pluginId  The chat transport's public id.
     * @param  string  $personId  The person's public id.
     * @param  string  $account  The account to tie.
     *
     * @throws \RuntimeException When the person or the transport is not found, or the gate did not open within a minute.
     */
    public static function run(string $gate, string $pluginFolders, string $pluginId, string $personId, string $account): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app->instance(PluginFolders::class, new PluginFolders([$pluginFolders], $app->make(LoggerInterface::class)));
        $plugin = $app->make(PluginRegistry::class)->find($pluginId);
        $person = $app->make(PersonRepository::class)->find($personId);
        if ($plugin === null || $person === null) {
            throw new \RuntimeException('The transport or the person is not there.');
        }
        $accounts = $app->make(ChatAccounts::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $actor = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'test:twoTiesAtOnce');
        try {
            $result = $app->make(ActorContext::class)->actingAs($actor, static fn (): mixed => $accounts->link($person, $plugin, $account, LinkedBy::Hand));
        } catch (QueryException) {
            fwrite(STDOUT, 'databaseError');

            return;
        }
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value : 'tied');
    }
}
