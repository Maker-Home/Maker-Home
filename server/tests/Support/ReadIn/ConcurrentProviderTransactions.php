<?php

declare(strict_types=1);

namespace Tests\Support\ReadIn;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\PaymentTransaction;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Integrations\PaymentTransactionType;
use App\Jobs\ReadIn\ReadProviderTransactions;
use App\Services\ReadIn\ProviderTransactions;
use App\Support\Memberships\Money;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that writes one page of a plugin's transactions at the same moment as another, for
 * the test of pages written together: each boots the application afresh against the run's database, so
 * their writes truly meet. Started as `php -r` with the run's environment, it says `ready` on a line of its
 * own and waits at the gate, a session lock the test holds; then writes the page as the reading does, with
 * no run lock, and prints how many it wrote.
 */
final class ConcurrentProviderTransactions
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  string  $prefix  What the company's id of each transaction of the page begins with.
     * @param  int  $count  How many the page holds.
     * @param  int  $at  When each was made, in seconds of the Unix epoch.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(int $pluginKey, string $prefix, int $count, int $at, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (int|string $value): string => var_export($value, true), [$pluginKey, $prefix, $count, $at, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and write.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  string  $prefix  What the company's id of each transaction of the page begins with.
     * @param  int  $count  How many the page holds.
     * @param  int  $at  When each was made, in seconds of the Unix epoch.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute.
     */
    public static function run(int $pluginKey, string $prefix, int $count, int $at, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('queuedJob:'.ReadProviderTransactions::key())));
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $transactions = $app->make(ProviderTransactions::class);
        $page = [];
        for ($index = 0; $index < $count; $index++) {
            $page[] = new PaymentTransaction($prefix.$index, PaymentTransactionType::Charge, null, new Money(1_000 + $index, 'USD'), (new \DateTimeImmutable)->setTimestamp($at));
        }

        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        fwrite(STDOUT, (string) $transactions->recordAll($pluginKey, $page));
    }
}
