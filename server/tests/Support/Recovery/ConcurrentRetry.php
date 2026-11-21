<?php

declare(strict_types=1);

namespace Tests\Support\Recovery;

use App\Contracts\ActorContext;
use App\Contracts\SettingsReader;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Recovery\RecoveryReader;
use App\Services\Recovery\RecoveryRetries;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Payments\GivenPaymentPluginUses;
use Tests\Support\StaticSettings;

/**
 * A process of its own that retries a case by hand while the test changes who pays for it, for the tests
 * of things sent together: it boots the application afresh against the run's database, reading the
 * test's own plugin folders, says `ready` on a line of its own, then orders the retry in a transaction of
 * its own and prints the public id of the person the charge is for, or the refusal's code.
 */
final class ConcurrentRetry
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $caseId  The case's public id.
     * @param  string  $adminId  The public id of the admin who orders the retry.
     * @param  string  $currency  The organization's currency, as the test sets it.
     * @param  string  $folders  The test's own plugin folders.
     */
    public static function command(string $caseId, string $adminId, string $currency, string $folders): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$caseId, $adminId, $currency, $folders])).');';
    }

    /**
     * Boot the application and retry.
     *
     * @param  string  $caseId  The case's public id.
     * @param  string  $adminId  The public id of the admin who orders the retry.
     * @param  string  $currency  The organization's currency.
     * @param  string  $folders  The test's own plugin folders.
     *
     * @throws \RuntimeException When the case or the admin is not there.
     */
    public static function run(string $caseId, string $adminId, string $currency, string $folders): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $settings[SystemSettings::ORGANIZATION_CURRENCY] = $currency;
        $app->instance(SettingsReader::class, $given = new StaticSettings($settings));
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $app->instance(PluginFolders::class, new PluginFolders([$folders, dirname(__DIR__).'/Integrations/Plugins'], $app->make(LoggerInterface::class)));
        GivenPaymentPluginUses::giveEveryPluginInUse($given, $app->make(PluginRegistry::class));
        $case = $app->make(RecoveryReader::class)->find($caseId) ?? throw new \RuntimeException('No such case.');
        $admin = (new Person)->newQuery()->where('public_id', $adminId)->first() ?? throw new \RuntimeException('No such admin.');
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        $retries = $app->make(RecoveryRetries::class);
        $answer = $app->make(ConnectionInterface::class)->transaction(static fn (): Charge|Refusal|null => $retries->retryByHand($case, $admin));
        $person = $answer instanceof Charge ? (new Person)->newQuery()->whereKey($answer->person_id)->value('public_id') : null;
        fwrite(STDOUT, $answer instanceof Refusal ? $answer->code->value : (string) $person);
    }
}
