<?php

declare(strict_types=1);

namespace Tests\Support\Payments;

use App\Contracts\ActorContext;
use App\Services\Integrations\PluginFolders;
use App\Services\Settings\SettingsStore;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use App\Support\Settings\SettingView;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;

/**
 * A process of its own that changes the payment settings' matrix in part, as changeSetting does, while
 * the test switches a payment plugin off, for the tests of things sent together: it boots the application
 * afresh against the run's database, reading the test's own plugin folders, connects, says `ready` and its
 * connection's backend id on a line of their own, so the test can watch that connection and no other wait,
 * then gives the plugin the admin column alone in a transaction of its own and prints `saved`, or the
 * refusal's code and, on a line of its own, its fields as JSON.
 */
final class ConcurrentPluginUsesChange
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $pluginId  The public id of the plugin given the admin column.
     * @param  string  $folders  The test's own plugin folders.
     */
    public static function command(string $pluginId, string $folders): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$pluginId, $folders])).');';
    }

    /**
     * Boot the application and change the matrix.
     *
     * @param  string  $pluginId  The public id of the plugin given the admin column.
     * @param  string  $folders  The test's own plugin folders.
     *
     * @throws \RuntimeException When the matrix is not declared.
     * @throws \JsonException When the refusal's fields cannot be written.
     */
    public static function run(string $pluginId, string $folders): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $app->instance(PluginFolders::class, new PluginFolders([$folders, dirname(__DIR__).'/Integrations/Plugins'], $app->make(LoggerInterface::class)));
        $store = $app->make(SettingsStore::class);
        $declaration = $store->declared(PaymentsSettings::PLUGIN_USES) ?? throw new \RuntimeException('The matrix is not declared.');
        $connection = $app->make(ConnectionInterface::class);
        // Connected before it says ready: a connection made later could be missing from what the test reads.
        $backend = $connection->scalar('SELECT pg_backend_pid()');
        fwrite(STDOUT, 'ready '.(is_int($backend) ? $backend : 0)."\n");
        fflush(STDOUT);
        // Each list of a merge patch is replaced whole, so the value is the same whatever an earlier test left.
        $patch = (object) ['recurringCharges' => [], 'singlePayments' => [], 'adminCharges' => [$pluginId]];
        $result = $connection->transaction(static fn (): SettingView|Refusal => $store->patch($declaration, $patch));
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value."\n".json_encode($result->fields, JSON_THROW_ON_ERROR) : 'saved');
    }
}
