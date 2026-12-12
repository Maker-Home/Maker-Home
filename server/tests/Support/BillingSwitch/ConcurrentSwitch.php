<?php

declare(strict_types=1);

namespace Tests\Support\BillingSwitch;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Memberships\MembershipBiller;
use App\Models\Memberships\Membership;
use App\Services\BillingSwitch\BillerSwitches;
use App\Services\Integrations\PluginFolders;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * One switch of a membership's biller, in a process of its own, for the tests of a switch beside another
 * write: it boots the application as a request would, prints its database connection's process id, waits
 * at a gate the test holds where it is given one, then switches the membership as an admin and prints what
 * came of it: the biller it has after, or the refusal's code and the words of its fields or its message.
 */
final class ConcurrentSwitch
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $membershipId  The membership's public id.
     * @param  MembershipBiller  $to  Who bills it from today.
     * @param  string  $reason  Why; empty for none.
     * @param  string  $currency  The organization's currency, as the test sets it.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at; empty for none.
     */
    public static function command(string $membershipId, MembershipBiller $to, string $reason, string $currency, string $folders, string $gate = ''): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$membershipId, $to->value, $reason, $currency, $folders, $gate])).');';
    }

    /**
     * Boot the application, say who it is, wait at the gate and switch the membership.
     *
     * @param  string  $membershipId  The membership's public id.
     * @param  string  $to  Who bills it from today, by its value.
     * @param  string  $reason  Why; empty for none.
     * @param  string  $currency  The organization's currency.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at; empty for none.
     *
     * @throws \RuntimeException When the membership is not there, or the gate did not open within a minute.
     */
    public static function run(string $membershipId, string $to, string $reason, string $currency, string $folders, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $settings[SystemSettings::ORGANIZATION_CURRENCY] = $currency;
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $app->instance(PluginFolders::class, new PluginFolders([$folders, dirname(__DIR__).'/Integrations/Plugins'], $app->make(LoggerInterface::class)));
        $membership = (new Membership)->newQuery()->where('public_id', $membershipId)->first() ?? throw new \RuntimeException('No such membership.');
        $pid = DB::scalar('select pg_backend_pid()');
        fwrite(STDOUT, 'ready '.(is_int($pid) ? (string) $pid : '0')."\n");
        fflush(STDOUT);
        if ($gate !== '') {
            $locks = $app->make(NamedLock::class);
            if (! $locks->acquireForSession($gate, 60.0)) {
                throw new \RuntimeException('The gate did not open.');
            }
            $locks->releaseForSession($gate);
        }
        $result = $app->make(BillerSwitches::class)->set($membership, MembershipBiller::from($to), $reason === '' ? null : $reason);
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value.' '.($result->fields === [] ? $result->message : implode(' ', $result->fields)) : $result->billed_by->value);
    }
}
