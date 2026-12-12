<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\HookAnnouncer;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PlanTerm;
use App\Enums\WorkingTable;
use App\Jobs\Billing\SendBillingNotice;
use App\Models\Memberships\Membership;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\PaymentMethods;
use App\Support\Billing\BillingSettings;
use App\Support\Ledger\DueItem;
use App\Support\Memberships\MembershipDetails;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Heads off what a renewal would meet (docs/design.md PAY-20, R669, MSG-2): a yearly renewal coming within
 * a setting's days is told to its payer, since the amount is large and long forgotten; a saved card that
 * still works today and expires before the next renewal within a setting's days that would be charged to
 * it, its plugin able to charge it, is announced as `paymentMethod.expiring` and told to its holder; a saved card whose last month has ended is told to its holder once, where something billed
 * here would next be charged to it and its plugin can still charge it, and a card that nothing would
 * charge tells nothing; and a payer who
 * holds no saved method that can be charged is told within the same days before a renewal that would be
 * charged. A renewal a free month covers is charged nothing, so it is told to nobody: a yearly renewal is
 * told before the first renewal past the free months left, and a card or a missing method before the first
 * renewal that would be charged. Only what this system bills is asked about, so a member the
 * import source bills is told nothing. A renewal held, and one that renews by invoice and so is never
 * charged, are not told of a missing method or of a card expired. Each is claimed once, for that renewal
 * or, for a card expired, for the last day it worked, in the working table
 * `coming_charge_announcements`, in the transaction that announces any hook and pushes the notice's job,
 * so a run made twice tells nobody twice. It reads when a renewal falls from the billing schedule, and
 * decides nothing of its own.
 */
final readonly class ComingCharges
{
    /** The claim of a yearly renewal told. */
    private const string RENEWAL = 'renewalComing';

    /** The claim of a card that expires before a renewal. */
    private const string CARD = 'cardExpiring';

    /** The claim of a card that has expired. */
    private const string CARD_EXPIRED = 'cardExpired';

    /** The claim of a payer with no saved method that can be charged before a renewal. */
    private const string NO_METHOD = 'noSavedMethod';

    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  BillingSchedule  $schedule  Who renews, and when.
     * @param  MembershipDueItems  $memberships  The memberships that renew, and their plans.
     * @param  PaymentMethods  $methods  Each payer's saved method.
     * @param  WorkingStore  $store  The claims.
     * @param  ConnectionResolverInterface  $connections  The transaction a claim, its hook and its job are written in. Its default connection is asked at each call.
     * @param  HookAnnouncer  $hooks  Announces a card that expires.
     * @param  Dispatcher  $jobs  Pushes each notice's job.
     * @param  MembershipDays  $days  Today.
     * @param  SettingsReader  $settings  How many days ahead.
     * @param  ChargeableMethods  $chargeable  Whether a payer's saved method can be charged.
     * @param  RenewalsByInvoice  $byInvoice  Which memberships renew by invoice.
     */
    public function __construct(
        private BillingSchedule $schedule,
        private MembershipDueItems $memberships,
        private PaymentMethods $methods,
        private WorkingStore $store,
        private ConnectionResolverInterface $connections,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private MembershipDays $days,
        private SettingsReader $settings,
        private ChargeableMethods $chargeable,
        private RenewalsByInvoice $byInvoice,
    ) {}

    /**
     * Announce what is coming, each once.
     *
     * @return array{renewals: int, cards: int, expiredCards: int, noSavedMethod: int} How many of each were announced now.
     */
    public function announce(): array
    {
        $today = $this->days->today();
        $renewals = 0;
        $through = MembershipDetails::addDays($today, $this->settings->integer(BillingSettings::YEARLY_RENEWAL_NOTICE_DAYS));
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
        $noMethod = 0;
        $through = MembershipDetails::addDays($today, $this->settings->integer(BillingSettings::CARD_EXPIRY_NOTICE_DAYS));
        foreach ($this->schedule->payersDue($through, MembershipBiller::Here) as $payerId) {
            $payer = Person::query()->where('public_id', $payerId)->first();
            if ($payer === null) {
                continue;
            }
            if (! $this->chargeable->holdsOne($payer)) {
                $noMethod += $this->noMethodAhead($payer, $today, $through);

                continue;
            }
            $method = $this->methods->savedFor($payer);
            $renewsOn = $this->nextChargedDay($payer, $today, $through);
            if ($method === null || $renewsOn === null || ! self::expiresBetween($method, $today, $renewsOn)) {
                continue;
            }
            $cards += $this->once(self::CARD, $method->public_id, $renewsOn, function () use ($method, $payer, $renewsOn): void {
                $this->hooks->announce(HookName::PaymentMethodExpiring, ['paymentMethodId' => $method->public_id, 'personId' => $payer->public_id, 'renewsOn' => $renewsOn]);
                $this->jobs->dispatch(new SendBillingNotice(BillingNotices::CARD_EXPIRING, $method->public_id, $renewsOn));
            });
        }

        return ['renewals' => $renewals, 'cards' => $cards, 'expiredCards' => $this->expiredCards($today), 'noSavedMethod' => $noMethod];
    }

    /**
     * Tell the holder of each saved card whose last month has ended, once for that card, of the next day
     * something billed here would be charged to it; a card that nothing would charge tells nothing, and
     * nor does one whose plugin can no longer charge it, whose holder is told they hold no saved method
     * that can be charged in its place. Only the cards not yet told of are read.
     *
     * @param  string  $today  Today, `Y-m-d`.
     * @return int How many were announced now.
     */
    private function expiredCards(string $today): int
    {
        [$year, $month] = array_map(intval(...), explode('-', $today));
        $told = $this->store->table(WorkingTable::ComingChargeAnnouncements)->where('type', self::CARD_EXPIRED)
            ->whereColumn('subject_id', 'payment_methods.public_id')
            ->whereRaw("renews_on = (make_date(payment_methods.expiry_year, payment_methods.expiry_month, 1) + interval '1 month' - interval '1 day')::date");
        $expired = PaymentMethod::query()->whereNotNull('saved_at')->whereNull('ended_at')
            ->whereNotNull('expiry_year')->whereNotNull('expiry_month')
            ->whereRaw('expiry_year * 12 + expiry_month < ?', [$year * 12 + $month])
            ->whereIn('person_id', $this->chargeable->holders())
            ->whereNotExists($told)
            ->orderBy('id')->get();
        $announced = 0;
        foreach ($expired as $method) {
            $holder = Person::query()->whereKey($method->person_id)->first();
            $chargedOn = $holder === null ? null : $this->nextChargedDay($holder, $today, null);
            if ($chargedOn === null) {
                continue;
            }
            $lastDay = self::lastDayOf($method);
            $announced += $this->once(self::CARD_EXPIRED, $method->public_id, $lastDay, function () use ($method, $chargedOn): void {
                $this->jobs->dispatch(new SendBillingNotice(BillingNotices::CARD_EXPIRED, $method->public_id, $chargedOn));
            });
        }

        return $announced;
    }

    /**
     * Tell a payer with no saved method that can be charged of their next renewal that would be charged,
     * once for that renewal: the soonest day after today and on or before a day on which something billed
     * here falls due that is not held and does not renew by invoice.
     *
     * @param  Person  $payer  The payer.
     * @param  string  $today  Today, `Y-m-d`.
     * @param  string  $through  The last day, `Y-m-d`.
     * @return int 1 where it was announced now, 0 where it was before or there is no such renewal.
     */
    private function noMethodAhead(Person $payer, string $today, string $through): int
    {
        $day = $this->nextChargedDay($payer, $today, $through);
        if ($day === null) {
            return 0;
        }
        $payerId = $payer->public_id;

        return $this->once(self::NO_METHOD, $payerId, $day, function () use ($payerId, $day): void {
            $this->jobs->dispatch(new SendBillingNotice(BillingNotices::NO_SAVED_METHOD, $payerId, $day));
        });
    }

    /**
     * The soonest day after today, and on or before a last day where one is given, on which something
     * billed here to a payer falls due that is not held, does not renew by invoice and is not covered by a
     * free month, so a run would charge it; null where there is none.
     *
     * @param  Person  $payer  The payer.
     * @param  string  $today  Today, `Y-m-d`.
     * @param  ?string  $through  The last day, `Y-m-d`; null for no last day.
     */
    private function nextChargedDay(Person $payer, string $today, ?string $through): ?string
    {
        $days = [];
        $pushed = false;
        foreach ($this->schedule->billedThings($payer->public_id, $today) as $thing) {
            $pushed = $pushed || $thing->nextChargeDate !== $thing->nextDueDate;
            foreach ([$thing->nextDueDate, $thing->nextChargeDate] as $due) {
                if ($due !== null && $due > $today && ($through === null || $due <= $through)) {
                    $days[$due] = true;
                }
            }
        }
        ksort($days, SORT_STRING);
        $last = array_key_last($days);
        $pastFreeMonths = $last === null || ! $pushed ? [] : $this->memberships->termsPastFreeMonths($payer->public_id, (string) $last);
        foreach (array_keys($days) as $day) {
            $day = (string) $day;
            $items = [
                ...array_values(array_filter($this->schedule->itemsDue($payer->public_id, $day, MembershipBiller::Here), static fn (DueItem $item): bool => $item->term === null || $item->term->startsOn === $day)),
                ...array_values(array_filter($pastFreeMonths, static fn (DueItem $item): bool => $item->term?->startsOn === $day)),
            ];
            if ($this->charged($items) !== []) {
                return $day;
            }
        }

        return null;
    }

    /**
     * Of some things due, those a run would charge: every one but a membership that renews by invoice and
     * a renewal a free month covers.
     *
     * @param  list<DueItem>  $items  The things.
     * @return list<DueItem>
     */
    private function charged(array $items): array
    {
        $ids = array_values(array_unique(array_map(static fn (DueItem $item): string => $item->forId, array_filter($items, static fn (DueItem $item): bool => $item->type === InvoiceLineType::MembershipTerm))));
        $byInvoice = $ids === [] ? [] : array_flip($this->byInvoice->byInvoiceOf(array_values(Membership::query()->whereIn('public_id', $ids)->get()->all())));

        return array_values(array_filter($items, static fn (DueItem $item): bool => $item->freeMonthReason === null && ($item->type !== InvoiceLineType::MembershipTerm || ! isset($byInvoice[$item->forId]))));
    }

    /**
     * Claim one announcement and, where it is new, do what it announces, in one transaction.
     *
     * @param  string  $type  What is announced.
     * @param  string  $subjectId  The public id of what it is about.
     * @param  string  $renewsOn  The renewal it is for, `Y-m-d`.
     * @param  \Closure(): void  $announce  What it does.
     * @return int 1 where it was announced now, 0 where it was before.
     */
    private function once(string $type, string $subjectId, string $renewsOn, \Closure $announce): int
    {
        return $this->connections->connection()->transaction(function () use ($type, $subjectId, $renewsOn, $announce): int {
            $claimed = $this->store->statement(
                WorkingTable::ComingChargeAnnouncements,
                'INSERT INTO coming_charge_announcements (type, subject_id, renews_on, announced_at) VALUES (?, ?, ?::date, ?::timestamptz) ON CONFLICT (type, subject_id, renews_on) DO NOTHING',
                [$type, $subjectId, $renewsOn, CarbonImmutable::instance($this->days->now())->utc()->format(self::MOMENT_FORMAT)],
            );
            if ($claimed !== 1) {
                return 0;
            }
            $announce();

            return 1;
        });
    }

    /**
     * Whether a method still works today and expires before a day: it works through the last day of the
     * month it expires in.
     *
     * @param  PaymentMethod  $method  The method.
     * @param  string  $today  Today, `Y-m-d`.
     * @param  string  $day  The day, `Y-m-d`.
     */
    private static function expiresBetween(PaymentMethod $method, string $today, string $day): bool
    {
        if ($method->expiry_month === null || $method->expiry_year === null) {
            return false;
        }
        $lastDay = self::lastDayOf($method);

        return $lastDay >= $today && $lastDay < $day;
    }

    /**
     * The last day a method with an expiry works: the last day of the month it expires in.
     *
     * @param  PaymentMethod  $method  The method, with an expiry.
     * @return string `Y-m-d`.
     */
    private static function lastDayOf(PaymentMethod $method): string
    {
        return (new \DateTimeImmutable(sprintf('%04d-%02d-01', (int) $method->expiry_year, (int) $method->expiry_month)))->modify('last day of this month')->format('Y-m-d');
    }
}
