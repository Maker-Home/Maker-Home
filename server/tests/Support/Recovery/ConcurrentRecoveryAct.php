<?php

declare(strict_types=1);

namespace Tests\Support\Recovery;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryHold;
use App\Services\Ledger\LedgerReader;
use App\Services\Recovery\RecoveryHolds;
use App\Services\Recovery\RecoveryReader;
use App\Services\Recovery\RecoveryReminders;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Database\Fixtures\LedgerFixture;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that acts on a case of a failed payment, for the tests of two acts at once: two of
 * these run together against the run's database, each booting the application afresh, so their
 * transactions truly meet. Started as `php -r` with the run's environment; once booted it says `ready` on
 * a line of its own and waits at the gate, a session lock the test holds, then acts and prints what came
 * of it: the public id of the hold an admin's hold answered, `ordered` for a reminder ordered, `paid` for
 * the case's invoice paid, or the code of a refusal.
 */
final class ConcurrentRecoveryAct
{
    /** Hold the case, for the reason the act's argument gives. */
    public const string HOLD = 'hold';

    /** Order a reminder about the case. */
    public const string REMIND = 'remind';

    /** Pay what the case's invoice owes, its argument being the invoice's public id. */
    public const string PAY = 'pay';

    /**
     * The `php -r` code that starts one act.
     *
     * @param  string  $gate  The session lock to wait at before acting.
     * @param  string  $act  One of this class's acts.
     * @param  string  $caseId  The case's public id.
     * @param  string  $adminId  The public id of the admin who acts.
     * @param  string  $argument  The reason of a hold, the invoice of a payment, or nothing.
     * @param  string  $currency  The organization's currency, as the test sets it.
     */
    public static function command(string $gate, string $act, string $caseId, string $adminId, string $argument, string $currency): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$gate, $act, $caseId, $adminId, $argument, $currency])).');';
    }

    /**
     * Boot the application, wait at the gate and act.
     *
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $act  One of this class's acts.
     * @param  string  $caseId  The case's public id.
     * @param  string  $adminId  The public id of the admin who acts.
     * @param  string  $argument  The reason of a hold, the invoice of a payment, or nothing.
     * @param  string  $currency  The organization's currency.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the case, the admin or the invoice is not there.
     */
    public static function run(string $gate, string $act, string $caseId, string $adminId, string $argument, string $currency): void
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
        $case = $app->make(RecoveryReader::class)->find($caseId) ?? throw new \RuntimeException('No such case.');
        $admin = (new Person)->newQuery()->where('public_id', $adminId)->first() ?? throw new \RuntimeException('No such admin.');
        $locks = $app->make(NamedLock::class);
        $database = $app->make(ConnectionInterface::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        if ($act === self::PAY) {
            $invoice = $app->make(LedgerReader::class)->invoice($argument) ?? throw new \RuntimeException('No such invoice.');
            $app->make(LedgerFixture::class)->pay($invoice);
            fwrite(STDOUT, 'paid');

            return;
        }
        if ($act === self::REMIND) {
            $reminders = $app->make(RecoveryReminders::class);
            $ordered = $database->transaction(static fn (): true|Refusal => $reminders->order($case, 'race'.bin2hex(random_bytes(4))));
            fwrite(STDOUT, $ordered === true ? 'ordered' : $ordered->code->value);

            return;
        }
        $holds = $app->make(RecoveryHolds::class);
        $held = $database->transaction(static fn (): RecoveryHold|Refusal => $holds->hold($case, ActedBy::person($admin), $argument));
        fwrite(STDOUT, $held instanceof RecoveryHold ? $held->public_id : $held->code->value);
    }
}
