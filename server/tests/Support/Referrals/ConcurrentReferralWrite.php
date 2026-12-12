<?php

declare(strict_types=1);

namespace Tests\Support\Referrals;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Services\Referrals\ReferralSettling;
use App\Support\Referrals\ReferralSettings;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that settles referrals, for the tests of
 * referrals settled at the same moment: several run together against the run's database, each booting the
 * application afresh, so their transactions truly meet. Started as `php -r` with the run's environment, the
 * organization's currency the test charges in and the type of reward; once booted, and once it has read the
 * records it names, it says `ready` on a line of its own and waits at the gate, a session lock the test holds,
 * then acts and prints its answer on one line.
 *
 * The acts, each with what it is given and what it prints:
 * - `settle` (none): runs the daily job's settling as the system, and prints how many it settled.
 */
final class ConcurrentReferralWrite
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $act  One of the acts above.
     * @param  list<string>  $values  What it is given, in the order above.
     * @param  string  $currency  The organization's currency the test charges in.
     * @param  string  $reward  The type of reward a referral gives.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $act, array $values, string $currency, string $reward, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string|array $value): string => var_export($value, true), [$act, $values, $currency, $reward, $gate])).');';
    }

    /**
     * Boot the application, read what the act names, wait at the gate and act.
     *
     * @param  string  $act  One of the acts above.
     * @param  list<string>  $values  What it is given.
     * @param  string  $currency  The organization's currency.
     * @param  string  $reward  The type of reward a referral gives.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute.
     * @throws \LogicException When the act is not one of those above.
     */
    public static function run(string $act, array $values, string $currency, string $reward, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $settings[SystemSettings::ORGANIZATION_CURRENCY] = $currency;
        $settings[ReferralSettings::REWARD] = $reward;
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $app->instance(ActorContext::class, new FakeActorContext($act === 'settle' ? FakeActorContext::job('referrals.settleReferrals') : FakeActorContext::person()));

        $write = match ($act) {
            'settle' => static fn (): string => (string) $app->make(ReferralSettling::class)->settleDue(),
            default => throw new \LogicException("No such act: {$act}."),
        };

        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        fwrite(STDOUT, $write());
    }
}
