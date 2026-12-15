<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\Sessions\TaughtTimes;
use App\Contracts\SettingsReader;
use App\Enums\InstructorPay\PaidHours;
use App\Enums\InstructorPay\PayArrangementType;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\InstructorPay\SubmittedPayArrangement;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\RefundLine;
use App\Models\People\Person;
use App\Models\Registrations\CheckIn;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Ledger\LedgerReader;
use App\Support\InstructorPay\EarningDetails;
use App\Support\Memberships\Money;
use App\Support\Money\Allocation;
use App\Support\Money\Rounding;
use App\Support\System\SystemSettings;

/**
 * What each instructor of a class earned, worked out from what the class kept when its attendance was
 * submitted ({@see PayAtSubmission}) and from the facts as they stand now (docs/design.md INS-3, INS-4,
 * P6): never from its program or its list of instructors as they stand later. Nothing is stored here, and
 * nothing of the ledger, the registrations or the class times is changed.
 *
 * - None, or nothing set: nothing.
 * - A flat amount: the amount for the class, divided by the percents kept.
 * - By the hour: each instructor's own hours, divided by nothing: the class's scheduled length, its end
 *   less its start, or the hours taught ({@see TaughtTimes}); the amount for each hour times the seconds, over 3600, to the nearest
 *   whole unit, a half up.
 * - By the head: the amount times the people checked in, each once for the class however many
 *   registrations they hold, with the most guests recorded as present with them, divided by the percents
 *   kept.
 * - A percent of the fees: that percent, to the nearest whole unit, a half up, of what the session's seats
 *   were paid less what was given back, before tax, with the materials fees where the terms count them,
 *   divided by the percents kept. A line paid in full keeps its price less what refunds gave back of the
 *   price; a line paid in part keeps what is kept of it, paid less given back, in the share its price
 *   bears to its total with tax, in whole units down.
 *
 * Each division is {@see Allocation::of()}: each instructor their percent of the whole in whole units
 * down, and the units left over one each to the instructors in the order of their row keys, as the
 * percents' leftover points go, so the instructors' figures total exactly what the class earned as a whole.
 */
final readonly class EarningFigures
{
    /** The seconds of an hour. */
    private const int HOUR = 3600;

    /**
     * @param  PayArrangementReader  $reader  What the class kept.
     * @param  TaughtTimes  $times  How long each instructor taught.
     * @param  LedgerReader  $ledger  What each line of the class's fees was paid and given back.
     * @param  SettingsReader  $settings  The organization's currency.
     */
    public function __construct(
        private PayArrangementReader $reader,
        private TaughtTimes $times,
        private LedgerReader $ledger,
        private SettingsReader $settings,
    ) {}

    /**
     * Each instructor's figure and what it was worked from; nothing for a class that kept none, none set
     * or nothing at all.
     *
     * @param  Session  $session  The class, its attendance submitted.
     * @return array<int, array{person: Person, amount: Money, details: EarningDetails}> By the instructors' row keys, in the order kept.
     */
    public function of(Session $session): array
    {
        $kept = $this->reader->keptOf([$session])[$session->id] ?? null;
        $terms = $kept instanceof SubmittedPayArrangement ? $kept->keptTerms() : null;
        if ($terms === null || $terms->type === PayArrangementType::None) {
            return [];
        }
        $shares = $this->reader->inForceOfSessions([$session])[$session->id][2];
        if ($shares === []) {
            return [];
        }
        $scheduled = max(0, $session->ends_at->getTimestamp() - $session->starts_at->getTimestamp());
        $taught = $this->times->getSecondsTaught($session, array_map(static fn (array $share): int => $share[0]->id, $shares));
        $heads = $this->headCounts([$session])[$session->id];
        $fees = $this->feesCollected([$session], $terms->type === PayArrangementType::FeePercent && $terms->materialsFeeCounts === true)[$session->id];
        $currency = $terms->amount->currency ?? $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        $percents = [];
        foreach ($shares as [$person, $percent]) {
            $percents[$person->id] = $percent;
        }
        $figures = [];
        foreach ($shares as [$person, $percent]) {
            $facts = new EarningDetails($terms, $scheduled, $taught[$person->id] ?? 0, $heads, $fees, $percent);
            $figures[$person->id] = [
                'person' => $person,
                'amount' => self::amountOf($facts, $person->id, $percents, $currency),
                'details' => $facts,
            ];
        }

        return $figures;
    }

    /**
     * One instructor's figure, in minor units, worked from facts of the class and the percents kept: what
     * the class earned as a whole divided by the percents, or by the hour their own hours undivided. The
     * same facts and percents always give the same figure, so a figure is worked out again from the facts
     * a line keeps.
     *
     * @param  EarningDetails  $facts  The facts, the instructor's own hours among them.
     * @param  int  $personKey  The instructor's row key.
     * @param  array<int, int>  $percents  Each instructor's percent of the class, by row key.
     * @param  string  $currency  The currency of the fees, where the terms state no amount of their own.
     */
    public static function amountOf(EarningDetails $facts, int $personKey, array $percents, string $currency): Money
    {
        $terms = $facts->terms;
        $amount = $terms->amount ?? new Money(0, $currency);
        $nothing = new Money(0, $amount->currency);

        return match ($terms->type) {
            PayArrangementType::None => $nothing,
            PayArrangementType::Flat => self::divided($amount, $percents)[$personKey] ?? $nothing,
            PayArrangementType::PerAttendee => self::divided($amount->multipliedBy($facts->headCount), $percents)[$personKey] ?? $nothing,
            PayArrangementType::FeePercent => self::divided(new Money($facts->feesCollected, $amount->currency)->fraction((int) $terms->percent, 100, Rounding::HalfUp), $percents)[$personKey] ?? $nothing,
            PayArrangementType::Hourly => $amount->fraction($terms->hours === PaidHours::Scheduled ? $facts->scheduledSeconds : $facts->taughtSeconds, self::HOUR, Rounding::HalfUp),
        };
    }

    /**
     * A whole divided by percents ({@see Allocation::of()}): each part in whole units down, the units left
     * over one each to the people of the lowest row keys who have a percent above nothing. Where nobody has
     * a percent above nothing, every part is nothing.
     *
     * @param  Money  $whole  What the class earned as a whole, nothing or more.
     * @param  array<int, int>  $percents  Each percent by the person's row key.
     * @return array<int, Money> Each part by the person's row key.
     */
    public static function divided(Money $whole, array $percents): array
    {
        if (array_filter($percents, static fn (int $percent): bool => $percent > 0) === []) {
            return array_map(static fn (int $percent): Money => new Money(0, $whole->currency), $percents);
        }
        $order = array_keys($percents);
        sort($order);

        return Allocation::of($whole, $percents, $order);
    }

    /**
     * The people checked in at each of some classes, each once however many registrations they hold for
     * it, with the most guests recorded as present with them: in one statement, however many classes. At a moment, only the check-ins made by then count,
     * so a report for a past day reads what was true then (docs/design.md REP-2).
     *
     * @param  list<Session>  $sessions  The classes.
     * @param  ?\DateTimeImmutable  $at  The moment; null for now, every check-in on file.
     * @return array<int, int> By the classes' row keys, every one given.
     */
    public function headCounts(array $sessions, ?\DateTimeImmutable $at = null): array
    {
        $heads = array_fill_keys(array_map(static fn (Session $session): int => $session->id, $sessions), 0);
        if ($heads === []) {
            return [];
        }
        $query = CheckIn::query()->whereNotNull('check_ins.checked_in_at')
            ->join('registrations', 'registrations.id', '=', 'check_ins.registration_id')
            ->whereIn('registrations.session_id', array_keys($heads));
        if ($at !== null) {
            $query->where('check_ins.checked_in_at', '<=', $at->format('Y-m-d H:i:s.uP'));
        }
        $rows = $query->groupBy('registrations.session_id', 'registrations.person_id')
            ->selectRaw('registrations.session_id, registrations.person_id, max(check_ins.guests_present) as guests')->toBase()->get()->all();
        foreach ($rows as $row) {
            /** @var object{session_id: int|string, person_id: int, guests: int|string|null} $row */
            $heads[(int) $row->session_id] += 1 + (int) $row->guests;
        }

        return $heads;
    }

    /**
     * What each of some classes' seats were paid less what was given back, before tax, with the materials
     * fees where asked, in minor units: the lines billed for the session's registrations and for seats bought
     * at the class. A line paid in full keeps its price less what refunds gave back of the price, as the
     * refunds' own rows say; only a line paid in part keeps a share of what is kept of it, in the share its
     * price bears to its total with tax, in whole units down ({@see self::priceShare()}). In the
     * organization's currency, in which every line is billed. In a fixed number of statements, however many
     * classes. At a moment, only the rows on file by then count (docs/design.md REP-2).
     *
     * @param  list<Session>  $sessions  The classes.
     * @param  bool  $materialsFee  Whether the materials fees count.
     * @param  ?\DateTimeImmutable  $at  The moment; null for now, every row on file.
     * @return array<int, int> By the classes' row keys, every one given.
     */
    public function feesCollected(array $sessions, bool $materialsFee, ?\DateTimeImmutable $at = null): array
    {
        $fees = array_fill_keys(array_map(static fn (Session $session): int => $session->id, $sessions), 0);
        if ($fees === []) {
            return [];
        }
        $types = [InvoiceLineType::ClassSeat->value];
        if ($materialsFee) {
            $types[] = InvoiceLineType::MaterialsFee->value;
        }
        $sessionKeyOf = [];
        foreach ($sessions as $session) {
            $sessionKeyOf[$session->public_id] = $session->id;
        }
        foreach (Registration::query()->whereIn('session_id', array_keys($fees))->toBase()->get(['public_id', 'session_id'])->all() as $registration) {
            /** @var object{public_id: string, session_id: int|string} $registration */
            $sessionKeyOf[$registration->public_id] = (int) $registration->session_id;
        }
        $lines = InvoiceLine::query()->whereIn('type', $types)->whereIn('for_record', array_keys($sessionKeyOf))->orderBy('id')->toBase()->get(['id', 'for_record'])->all();
        $sessionOf = [];
        foreach ($lines as $line) {
            /** @var object{id: int|string, for_record: string} $line */
            $sessionOf[(int) $line->id] = $sessionKeyOf[$line->for_record];
        }
        if ($sessionOf === []) {
            return $fees;
        }
        $refunds = RefundLine::query()->whereIn('invoice_line_id', array_keys($sessionOf))->whereNull('invoice_line_tax_id');
        if ($at !== null) {
            $refunds->where('created_at', '<=', $at->format('Y-m-d H:i:s.uP'));
        }
        $priceRefunded = array_map(intval(...), $refunds->groupBy('invoice_line_id')->selectRaw('invoice_line_id, sum(amount) as amount')->pluck('amount', 'invoice_line_id')->all());
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        foreach ($this->ledger->figures(array_keys($sessionOf), $at) as $key => $figures) {
            $kept = max(0, $figures->paid - $figures->refunded);
            $price = $figures->total - $figures->tax;
            if ($kept <= 0 || $figures->total <= 0 || $price <= 0) {
                continue;
            }
            $fees[$sessionOf[$key]] += $figures->paid >= $figures->total
                ? max(0, $price - ($priceRefunded[$key] ?? 0))
                : self::priceShare(new Money($kept, $currency), $price, $figures->total)->amount;
        }

        return $fees;
    }

    /**
     * The price's part of what is kept of a line paid in part: what is kept, in the share the line's price
     * bears to its total with tax, rounded down (docs/design.md INS-3).
     *
     * @param  Money  $kept  What is kept of the line, paid less given back.
     * @param  int  $price  The line's price before tax, in minor units, above nothing.
     * @param  int  $total  The line's total with tax, in minor units, above nothing.
     */
    private static function priceShare(Money $kept, int $price, int $total): Money
    {
        return $kept->fraction($price, $total, Rounding::Floor);
    }
}
