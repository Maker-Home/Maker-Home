<?php

declare(strict_types=1);

namespace Tests\Support\Memberships;

use App\Contracts\ActorContext;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Memberships\PlanChangeTimeframe;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\Memberships\MembershipPlanChanges;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that changes a membership's plan, or cancels the membership, at the same moment as
 * another, as two presses at once do, for the tests of things sent together (docs/design.md MEM-7, MEM-9):
 * several run together against the run's database, each booting the application afresh, so their writes
 * truly meet. Started as `php -r` with the run's environment; once booted it says `ready` on a line of its
 * own and waits at the gate, a session lock the test holds, then acts: a change is made as an admin makes a
 * move down for the end of the paid term, the payer named as asking, and a cancel as the payer; it prints
 * `changed` or `canceled`, or the refusal's code. An exception is left to end the process with its message,
 * which the test reads as a failure.
 */
final class ConcurrentPlanChange
{
    /** The act that changes the plan. */
    public const string CHANGE = 'change';

    /** The act that cancels the membership. */
    public const string CANCEL = 'cancel';

    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $act  {@see CHANGE} or {@see CANCEL}.
     * @param  string  $membershipId  The membership's public id.
     * @param  string  $payerId  The public id of the person who pays for it, who acts.
     * @param  string  $planId  The public id of the plan to move to; unread for a cancel.
     * @param  string  $effectiveOn  The day the change takes effect, `Y-m-d`; unread for a cancel.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $act, string $membershipId, string $payerId, string $planId, string $effectiveOn, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$act, $membershipId, $payerId, $planId, $effectiveOn, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and act.
     *
     * @param  string  $act  {@see CHANGE} or {@see CANCEL}.
     * @param  string  $membershipId  The membership's public id.
     * @param  string  $payerId  The payer's public id.
     * @param  string  $planId  The plan's public id.
     * @param  string  $effectiveOn  The day it takes effect.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or an id names nothing.
     */
    public static function run(string $act, string $membershipId, string $payerId, string $planId, string $effectiveOn, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        // The fixture's plans are priced in this currency, and a change is priced before it is written.
        $settings[SystemSettings::ORGANIZATION_CURRENCY] = 'USD';
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $membership = (new Membership)->newQuery()->where('public_id', $membershipId)->first() ?? throw new \RuntimeException('No such membership.');
        $payer = (new Person)->newQuery()->where('public_id', $payerId)->first() ?? throw new \RuntimeException('No such person.');
        $plan = (new Plan)->newQuery()->where('public_id', $planId)->first();
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        if ($act === self::CANCEL) {
            $answer = $app->make(MembershipRepository::class)->cancel($membership, ActedBy::person($payer));
            fwrite(STDOUT, $answer instanceof Refusal ? $answer->code->value : 'canceled');

            return;
        }
        if ($plan === null) {
            throw new \RuntimeException('No such plan.');
        }
        $answer = $app->make(MembershipPlanChanges::class)->change($membership, $plan, PlanChangeTimeframe::TermEnd, $effectiveOn, null, ShownPlanChange::of($app->make(MembershipPlanChanges::class), $membership, $plan, PlanChangeTimeframe::TermEnd), ActedBy::person($payer), false, true);
        fwrite(STDOUT, $answer instanceof Refusal ? $answer->code->value : 'changed');
    }
}
