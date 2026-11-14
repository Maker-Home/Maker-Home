<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\Notifications\ChatAccounts;
use App\Contracts\People\PersonRecords;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\CredentialKind;
use App\Enums\Notifications\TiedBy;
use App\Services\Integrations\ProviderFolders;
use App\Services\Integrations\ProviderRegistry;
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
     * @param  string  $providerFolders  The folder the test's own providers are placed in.
     * @param  string  $providerId  The chat transport's public id.
     * @param  string  $personId  The person's public id.
     * @param  string  $account  The account to tie.
     */
    public static function command(string $gate, string $providerFolders, string $providerId, string $personId, string $account): string
    {
        return 'require "vendor/autoload.php"; \Tests\Support\Notifications\ConcurrentChatTie::run('
            .implode(', ', array_map(static fn (string $argument): string => var_export($argument, true), [$gate, $providerFolders, $providerId, $personId, $account])).');';
    }

    /**
     * Boot the application, wait at the gate and tie.
     *
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $providerFolders  The folder the test's own providers are placed in.
     * @param  string  $providerId  The chat transport's public id.
     * @param  string  $personId  The person's public id.
     * @param  string  $account  The account to tie.
     *
     * @throws \RuntimeException When the person or the transport is not found, or the gate did not open within a minute.
     */
    public static function run(string $gate, string $providerFolders, string $providerId, string $personId, string $account): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app->instance(ProviderFolders::class, new ProviderFolders([$providerFolders], $app->make(LoggerInterface::class)));
        $provider = $app->make(ProviderRegistry::class)->find($providerId);
        $person = $app->make(PersonRecords::class)->find($personId);
        if ($provider === null || $person === null) {
            throw new \RuntimeException('The transport or the person is not there.');
        }
        $accounts = $app->make(ChatAccounts::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
        $actor = new Actor(origin: ActorOrigin::Job, kind: ActorKind::System, credentialKind: CredentialKind::None, requestId: null, cause: 'test:twoTiesAtOnce');
        try {
            $answer = $app->make(ActorContext::class)->actingAs($actor, static fn (): mixed => $accounts->tie($person, $provider, $account, TiedBy::Hand));
        } catch (QueryException) {
            fwrite(STDOUT, 'databaseError');

            return;
        }
        fwrite(STDOUT, $answer instanceof Refusal ? $answer->code->value : 'tied');
    }
}
