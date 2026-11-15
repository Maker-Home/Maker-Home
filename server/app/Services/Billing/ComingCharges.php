<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\HookAnnouncer;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PlanTerm;
use App\Enums\WorkingTable;
use App\Jobs\Billing\SendBillingNotice;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\PaymentMethods;
use App\Support\Billing\BillingSettings;
use App\Support\Memberships\MembershipFacts;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;

/**
 * Heads off what a renewal would meet (docs/design.md PAY-20, MSG-2): a yearly renewal coming within a
 * setting's days is told to its payer, since the amount is large and long forgotten; and a saved card that
 * runs out before a renewal within a setting's days is announced as `paymentMethod.expiring` and told to
 * its holder. Each is claimed once for that renewal in the working table `coming_charge_announcements`, in
 * the transaction that announces the hook and pushes the notice's job, so a run made twice tells nobody
 * twice. It reads when a renewal falls from the billing schedule, and decides nothing of its own.
 */
final readonly class ComingCharges
{
    /** The claim of a yearly renewal told. */
    private const string RENEWAL = 'renewalComing';

    /** The claim of a card that runs out before a renewal. */
    private const string CARD = 'cardExpiring';

    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  BillingSchedule  $schedule  Who renews, and when.
     * @param  MembershipDueItems  $memberships  The memberships that renew, and their plans.
     * @param  PaymentMethods  $methods  Each payer's saved method.
     * @param  WorkingStore  $store  The claims.
     * @param  ConnectionInterface  $database  The transaction a claim, its hook and its job are written in.
     * @param  HookAnnouncer  $hooks  Announces a card that runs out.
     * @param  Dispatcher  $jobs  Pushes each notice's job.
     * @param  MembershipDays  $days  Today.
     * @param  SettingsReader  $settings  How many days ahead.
     */
    public function __construct(
        private BillingSchedule $schedule,
        private MembershipDueItems $memberships,
        private PaymentMethods $methods,
        private WorkingStore $store,
        private ConnectionInterface $database,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private MembershipDays $days,
        private SettingsReader $settings,
    ) {}

    /**
     * Announce what is coming, each once.
     *
     * @return array{renewals: int, cards: int} How many of each were announced now.
     */
    public function announce(): array
    {
        $today = $this->days->today();
        $renewals = 0;
        $through = MembershipFacts::addDays($today, $this->settings->integer(BillingSettings::YEARLY_RENEWAL_NOTICE_DAYS));
        foreach ($this->memberships->renewingBetween($today, $through) as $renewing) {
            if ($renewing['plan']->term !== PlanTerm::Yearly) {
                continue;
            }
            $membershipId = $renewing['membership']->public_id;
            $renewals += $this->once(self::RENEWAL, $membershipId, $renewing['renewsOn'], function () use ($membershipId, $renewing): void {
                $this->jobs->dispatch(new SendBillingNotice(BillingNotices::RENEWAL_COMING, $membershipId, $renewing['renewsOn']));
            });
        }
        $cards = 0;
        $through = MembershipFacts::addDays($today, $this->settings->integer(BillingSettings::CARD_EXPIRY_NOTICE_DAYS));
        foreach ($this->schedule->payersDue($through, MembershipBiller::Here) as $payerId) {
            $payer = Person::query()->where('public_id', $payerId)->first();
            $method = $payer === null ? null : $this->methods->savedFor($payer);
            $renewsOn = $this->nextRenewal($payerId, $today, $through);
            if ($payer === null || $method === null || $renewsOn === null || ! self::runsOutBefore($method, $renewsOn)) {
                continue;
            }
            $cards += $this->once(self::CARD, $method->public_id, $renewsOn, function () use ($method, $payer, $renewsOn): void {
                $this->hooks->announce(HookName::PaymentMethodExpiring, ['paymentMethodId' => $method->public_id, 'personId' => $payer->public_id, 'renewsOn' => $renewsOn]);
                $this->jobs->dispatch(new SendBillingNotice(BillingNotices::CARD_EXPIRING, $method->public_id, $renewsOn));
            });
        }

        return ['renewals' => $renewals, 'cards' => $cards];
    }

    /**
     * The soonest day after today and on or before a day that something billed to a payer falls due.
     *
     * @param  string  $payerId  The payer's public id.
     * @param  string  $today  Today, `Y-m-d`.
     * @param  string  $through  The last day, `Y-m-d`.
     */
    private function nextRenewal(string $payerId, string $today, string $through): ?string
    {
        $soonest = null;
        foreach ($this->schedule->billedThings($payerId, $today) as $thing) {
            $due = $thing->nextDueOn;
            if ($due !== null && $due > $today && $due <= $through && ($soonest === null || $due < $soonest)) {
                $soonest = $due;
            }
        }

        return $soonest;
    }

    /**
     * Claim one announcement and, where it is new, do what it announces, in one transaction.
     *
     * @param  string  $kind  What is announced.
     * @param  string  $subjectId  The public id of what it is about.
     * @param  string  $renewsOn  The renewal it is for, `Y-m-d`.
     * @param  \Closure(): void  $announce  What it does.
     * @return int 1 where it was announced now, 0 where it was before.
     */
    private function once(string $kind, string $subjectId, string $renewsOn, \Closure $announce): int
    {
        return $this->database->transaction(function () use ($kind, $subjectId, $renewsOn, $announce): int {
            $claimed = $this->store->statement(
                WorkingTable::ComingChargeAnnouncements,
                'INSERT INTO coming_charge_announcements (kind, subject_id, renews_on, announced_at) VALUES (?, ?, ?::date, ?::timestamptz) ON CONFLICT (kind, subject_id, renews_on) DO NOTHING',
                [$kind, $subjectId, $renewsOn, CarbonImmutable::instance($this->days->now())->utc()->format(self::MOMENT_FORMAT)],
            );
            if ($claimed !== 1) {
                return 0;
            }
            $announce();

            return 1;
        });
    }

    /**
     * Whether a method runs out before a day: it works through the last day of the month it expires in.
     *
     * @param  PaymentMethod  $method  The method.
     * @param  string  $day  The day, `Y-m-d`.
     */
    private static function runsOutBefore(PaymentMethod $method, string $day): bool
    {
        if ($method->expiry_month === null || $method->expiry_year === null) {
            return false;
        }

        return (new \DateTimeImmutable(sprintf('%04d-%02d-01', $method->expiry_year, $method->expiry_month)))->modify('last day of this month')->format('Y-m-d') < $day;
    }
}
