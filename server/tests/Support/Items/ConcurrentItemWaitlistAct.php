<?php

declare(strict_types=1);

namespace Tests\Support\Items;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Models\People\Person;
use App\Services\Integrations\PluginFolders;
use App\Services\Items\Items;
use App\Services\Items\ItemWaitlists;
use App\Services\Items\RecurringItems;
use App\Support\Items\ItemTake;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Fixtures\RecurringItemFixture;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that acts on an item's waitlist at the same moment as another, for the tests of
 * things sent together: it takes the item for a person, as the person pressing Take does, or runs the
 * job that clears the offers that ran out and offers on. Its clock stands at a moment the test gives, so a
 * take and the job can meet on either side of an offer's end. Started as `php -r` with the run's
 * environment; once booted it says `ready` on a line of its own and waits at the gate, a session lock the
 * test holds, then acts and prints `taken`, `run`, or the refusal's code. An exception is left to end the
 * process with its message, which the test reads as a failure.
 */
final class ConcurrentItemWaitlistAct
{
    /** Take the item. */
    public const string TAKE = 'take';

    /** Run the job. */
    public const string RUN = 'run';

    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $act  {@see self::TAKE} or {@see self::RUN}.
     * @param  string  $holderId  The public id of the person who takes it; empty for the job.
     * @param  string  $termId  The public id of the term; empty for the job.
     * @param  string  $at  The moment its clock stands at, `U.u`.
     * @param  string  $currency  The organization's currency, as the test sets it.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $act, string $holderId, string $termId, string $at, string $currency, string $folders, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$act, $holderId, $termId, $at, $currency, $folders, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and act.
     *
     * @param  string  $act  {@see self::TAKE} or {@see self::RUN}.
     * @param  string  $holderId  The person's public id; empty for the job.
     * @param  string  $termId  The term's public id; empty for the job.
     * @param  string  $at  The moment its clock stands at, `U.u`.
     * @param  string  $currency  The organization's currency.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or an id names nothing.
     */
    public static function run(string $act, string $holderId, string $termId, string $at, string $currency, string $folders, string $gate): void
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
        $app->instance(ActorContext::class, new FakeActorContext($act === self::TAKE ? FakeActorContext::person() : FakeActorContext::job('scheduledJob:test')));
        $app->instance(PluginFolders::class, new PluginFolders([$folders, dirname(__DIR__).'/Integrations/Plugins'], $app->make(LoggerInterface::class)));
        $moment = CarbonImmutable::createFromFormat('U.u', $at) ?: throw new \RuntimeException('Not a moment.');
        CarbonImmutable::setTestNow($moment);
        Carbon::setTestNow($moment);
        $locks = $app->make(NamedLock::class);
        if ($act === self::TAKE) {
            $holder = (new Person)->newQuery()->where('public_id', $holderId)->first() ?? throw new \RuntimeException('No such person.');
            $term = $app->make(Items::class)->findTerm($termId)[0] ?? throw new \RuntimeException('No such term.');
            $holdings = $app->make(RecurringItems::class);
            $shown = RecurringItemFixture::shown($holdings, $holder, $term);
            self::atGate($locks, $gate);
            $result = $holdings->take(new ItemTake($holder, $term, $holder, $shown));
            fwrite(STDOUT, $result instanceof Refusal ? $result->code->value : 'taken');

            return;
        }
        $waitlists = $app->make(ItemWaitlists::class);
        self::atGate($locks, $gate);
        $waitlists->runAll();
        fwrite(STDOUT, 'run');
    }

    /**
     * Say ready, and wait at the gate until the test opens it.
     *
     * @param  NamedLock  $locks  The locks.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute.
     */
    private static function atGate(NamedLock $locks, string $gate): void
    {
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
    }
}
