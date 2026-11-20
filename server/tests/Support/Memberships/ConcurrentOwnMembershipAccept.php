<?php

declare(strict_types=1);

namespace Tests\Support\Memberships;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Memberships\MembershipInvitationResponse;
use App\Models\Memberships\MembershipInvitation;
use App\Models\People\Person;
use App\Services\Billing\BillingSchedule;
use App\Services\Integrations\PluginFolders;
use App\Services\Memberships\MembershipInvitations;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\FakePaymentCompany;
use Tests\Support\StaticSettings;

/**
 * A process of its own that does one piece of the work about a person who pays for a membership of their own
 * and takes a place on another payer's plan, at the same moment as others, for the tests of work sent together
 * (docs/design.md MEM-2, PAY-16): several run together against the run's database, each booting the
 * application afresh, reading the test's own plugin folders and set to the test's moment, so their writes truly
 * meet. Started as `php -r`; once booted and once it has read the records it names, it says `ready` on a line
 * of its own and waits at the gate, a session lock the test holds, then works and prints its answer on one
 * line. An exception is left to end the process with its message, which the test reads as a failure.
 *
 * The work, each with what it is given and what it prints:
 * - `accept` (invitation, date of birth, refund amount): the person accepts the invitation by its link with
 *   that refund, and prints `accepted`, or the refusal's code.
 * - `bill` (payer, day): the billing schedule bills the payer's account for the day, as the hour's job does,
 *   and prints `charged`, `billed`, or the refusal's code.
 */
final class ConcurrentOwnMembershipAccept
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $work  One of the pieces of work above.
     * @param  list<string>  $values  What it is given, in the order above.
     * @param  string  $currency  The organization's currency the test charges in.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $moment  The test's moment, ISO 8601.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $work, array $values, string $currency, string $folders, string $moment, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string|array $value): string => var_export($value, true), [$work, $values, $currency, $folders, $moment, $gate])).');';
    }

    /**
     * Boot the application, read what the work names, wait at the gate and work.
     *
     * @param  string  $work  One of the pieces of work above.
     * @param  list<string>  $values  What it is given.
     * @param  string  $currency  The organization's currency.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $moment  The test's moment.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or a record named is not there.
     * @throws \LogicException When the work is not one of those above.
     */
    public static function run(string $work, array $values, string $currency, string $folders, string $moment, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        Carbon::setTestNow($moment);
        CarbonImmutable::setTestNow($moment);
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $settings[SystemSettings::ORGANIZATION_CURRENCY] = $currency;
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $app->instance(PluginFolders::class, new PluginFolders([$folders, dirname(__DIR__).'/Integrations/Plugins'], $app->make(LoggerInterface::class)));
        $app->instance(FakePaymentCompany::class, new FakePaymentCompany);
        $act = match ($work) {
            'accept' => self::accepting($app, $values[0], $values[1], new Money((int) $values[2], $currency)),
            'bill' => self::billing($app, $values[0], $values[1]),
            default => throw new \LogicException("No such work: {$work}."),
        };
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
        fwrite(STDOUT, $act());
    }

    /**
     * Accept an invitation with a refund, as its link does.
     *
     * @param  Application  $app  The application.
     * @param  string  $invitationId  The invitation's public id.
     * @param  string  $dateOfBirth  The date of birth given, `Y-m-d`.
     * @param  Money  $refund  The refund shown.
     * @return \Closure(): string The work, answering what it prints.
     *
     * @throws \RuntimeException When the invitation is not there.
     */
    private static function accepting(Application $app, string $invitationId, string $dateOfBirth, Money $refund): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $invitation = (new MembershipInvitation)->newQuery()->where('public_id', $invitationId)->first() ?? throw new \RuntimeException('No such invitation.');
        $invitations = $app->make(MembershipInvitations::class);

        return static function () use ($invitations, $invitation, $dateOfBirth, $refund): string {
            $answer = $invitations->respond($invitation, MembershipInvitationResponse::Accepted, $dateOfBirth, $refund);

            return $answer instanceof Refusal ? $answer->code->value : 'accepted';
        };
    }

    /**
     * Bill a payer's account for a day, as the hour's job does.
     *
     * @param  Application  $app  The application.
     * @param  string  $payerId  The payer's public id.
     * @param  string  $day  The day, `Y-m-d`.
     * @return \Closure(): string The work, answering what it prints.
     *
     * @throws \RuntimeException When the payer is not there.
     */
    private static function billing(Application $app, string $payerId, string $day): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('queuedJob:billing')));
        $payer = (new Person)->newQuery()->where('public_id', $payerId)->first() ?? throw new \RuntimeException('No such payer.');
        $schedule = $app->make(BillingSchedule::class);

        return static function () use ($schedule, $payer, $day): string {
            $run = $schedule->run($payer, $day);
            if ($run instanceof Refusal) {
                return $run->code->value;
            }

            return $run->charge === null ? 'billed' : 'charged';
        };
    }
}
