<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Pricing\ClaimingOrderType;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Pricing\DiscountCode;
use App\Models\Pricing\DiscountRedemption;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionSeats;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineFigures;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Money\Rounding;
use App\Support\Pricing\ClaimingOrder;
use App\Support\Refusal;
use App\Support\Registrations\PricingLevelChangeQuote;
use App\Support\Registrations\PricingLevelChangeRule;
use App\Support\Sessions\PricingLevelDetails;
use App\Support\Sessions\SeatsTaken;
use App\Support\Sessions\SessionRuleSet;

/**
 * The rule of changing the pricing level of a registration and what a change costs (EVT-44):
 * who may change it and until when, and the new level priced for its person today, line by line against
 * what the registration's lines stand at, the discount code its call claimed worked again. It reads and
 * writes nothing else, so the answers of a registration ask it without what a change itself needs.
 */
final readonly class PricingLevelChangeRules
{
    /**
     * @param  SessionRepository  $sessions  A session's rules.
     * @param  RegistrationReader  $reader  A registration's lines.
     * @param  RegistrationTermsReader  $terms  When a session starts.
     * @param  RegistrationChecks  $checks  Whether a person is priced as a member, and what a seat is billed.
     * @param  SeatsTaken  $seats  The seats of each level taken, held ones among them.
     * @param  PriceQuotes  $quotes  Prices the new level.
     * @param  LedgerReader  $ledgerReader  What each line stands at.
     * @param  MembershipDays  $today  The day a price is for.
     * @param  SessionDays  $days  The moment now, and the organization's clock.
     */
    public function __construct(
        private SessionRepository $sessions,
        private RegistrationReader $reader,
        private RegistrationTermsReader $terms,
        private RegistrationChecks $checks,
        private SeatsTaken $seats,
        private PriceQuotes $quotes,
        private LedgerReader $ledgerReader,
        private MembershipDays $today,
        private SessionDays $days,
    ) {}

    /**
     * The rule for some registrations at once, as their answers give it: each one's session, rules and start
     * read together.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @param  array<int, Session>  $sessions  Their sessions, by row key.
     * @param  array<int, SessionRuleSet>  $sets  Their sessions' rules, by the sessions' row keys.
     * @param  array<int, \DateTimeImmutable>  $startsAt  When each registration's session starts, by the registration's row key.
     * @param  \Closure(Registration): bool  $byStaff  Whether the caller changes it as an admin or an instructor.
     * @return array<int, PricingLevelChangeRule> By the registrations' row keys.
     */
    public function rulesOf(array $registrations, array $sessions, array $sets, array $startsAt, \Closure $byStaff): array
    {
        $now = $this->days->now();
        $rules = [];
        foreach ($registrations as $registration) {
            $session = $sessions[$registration->session_id] ?? throw new \LogicException('A registration names its event.');
            $rules[$registration->id] = $this->decide($registration, $session, $sets[$session->id] ?? throw new \LogicException('An event has its rules.'), $startsAt[$registration->id] ?? throw new \LogicException('A registration has its event\'s start.'), $byStaff($registration), $now);
        }

        return $rules;
    }

    /**
     * The rule for one registration, read now.
     *
     * @param  Registration  $registration  The registration.
     * @param  bool  $byStaff  Whether the caller changes it as an admin or an instructor.
     */
    public function ruleOf(Registration $registration, bool $byStaff): PricingLevelChangeRule
    {
        $session = Session::query()->whereKey($registration->session_id)->firstOrFail();

        return $this->decide($registration, $session, $this->sessions->rulesOf($session), $this->startOf($registration, $session), $byStaff, $this->days->now());
    }

    /**
     * What a change of a registration to each other level it may take costs or gives back: each level offered
     * but its own, by its public id. A level sold out is left in.
     *
     * @param  Registration  $registration  The registration.
     * @return array<string, PricingLevelChangeQuote|Refusal> By the level's public id; a refusal where it
     *                                                        cannot be priced.
     */
    public function quotesOf(Registration $registration): array
    {
        $session = Session::query()->whereKey($registration->session_id)->firstOrFail();
        $rules = $this->sessions->rulesOf($session);
        $quotes = [];
        foreach ($rules->offered() as $level) {
            if ($level->key !== $registration->pricing_level_id) {
                $quotes[$level->id] = $this->quote($registration, $session, $rules, $level);
            }
        }

        return $quotes;
    }

    /**
     * The levels of a session that are sold out now, by their public ids: their number reached, the seats
     * held among them.
     *
     * @param  Session  $session  The session.
     * @return list<string>
     */
    public function soldOutOf(Session $session): array
    {
        $rules = $this->sessions->rulesOf($session);
        $taken = $this->seats->ofLevels([$session->id])[$session->id] ?? [];
        $soldOut = [];
        foreach ($rules->offered() as $level) {
            $left = SessionSeats::levelLeft($level, $taken);
            if ($left !== null && $left <= 0) {
                $soldOut[] = $level->id;
            }
        }

        return $soldOut;
    }

    /**
     * The one rule (EVT-44): whether a registration's level may be changed now by an admin or an instructor,
     * or by its person, and until when a person may.
     *
     * @param  Registration  $registration  The registration.
     * @param  Session  $session  Its session.
     * @param  SessionRuleSet  $rules  Its session's rules.
     * @param  \DateTimeImmutable  $startsAt  When its session starts.
     * @param  bool  $byStaff  Whether it is changed as an admin or an instructor.
     * @param  \DateTimeImmutable  $now  The moment now.
     */
    public function decide(Registration $registration, Session $session, SessionRuleSet $rules, \DateTimeImmutable $startsAt, bool $byStaff, \DateTimeImmutable $now): PricingLevelChangeRule
    {
        $seconds = $rules->pricingLevelChangeSecondsBefore;
        $until = $byStaff || $seconds === null ? null : $startsAt->modify("-{$seconds} seconds");
        $what = $rules->program->isClass() ? 'class' : 'event';
        $refusal = match (true) {
            $registration->canceled_at !== null => new Refusal(RefusalCode::RegistrationNotValid, 'This registration was canceled, so its option can\'t be changed.', 'A canceled registration keeps its pricing level.'),
            $session->canceled_at !== null => new Refusal(RefusalCode::SessionCanceled, "This {$what} was canceled, so its options can't be changed.", 'The event is canceled.'),
            ! $rules->several() => new Refusal(RefusalCode::PricingLevelChangeNotAllowed, "This {$what} doesn't allow changes.", 'The event offers one pricing level, so there is none to change to.'),
            $byStaff && $session->attendance_submitted_at !== null => new Refusal(RefusalCode::AttendanceSubmitted, 'You can\'t change this after attendance is submitted.', 'The event\'s attendance is submitted, after which no pricing level changes.'),
            $byStaff => null,
            $seconds === null => new Refusal(RefusalCode::PricingLevelChangeNotAllowed, "This {$what} doesn't allow changes.", 'The event lets no person change the pricing level of their own registration.'),
            $until !== null && $now >= $until => new Refusal(RefusalCode::PricingLevelChangeClosed, 'You can\'t change this after '.$this->days->local($until)->format('l, F j \a\t g:i a').'.', "A person changes the pricing level until {$seconds} seconds before the event starts."),
            default => null,
        };

        return new PricingLevelChangeRule($refusal, $until);
    }

    /**
     * When a registration's session starts.
     *
     * @param  Registration  $registration  The registration.
     * @param  Session  $session  Its session.
     */
    public function startOf(Registration $registration, Session $session): \DateTimeImmutable
    {
        return $this->terms->of([$registration], [$session->id => $session])[$registration->id]->startsAt;
    }

    /**
     * What a change to a level costs or gives back: the new level priced for the person today, the discount
     * code the registration was priced with worked again on it where it still holds, each line type set
     * against what the registration's lines of that type stand at, tax included. A registration an admin
     * gave at no charge stays at no charge, so nothing is paid or given back.
     *
     * @param  Registration  $registration  The registration.
     * @param  Session  $session  Its session.
     * @param  SessionRuleSet  $rules  Its session's rules.
     * @param  PricingLevelDetails  $level  The level it changes to.
     * @param  bool  $paid  Whether the difference was paid already, so what costs more is now paid too and
     *                      only what costs less is asked.
     * @return PricingLevelChangeQuote|Refusal What the price quote refuses.
     */
    public function quote(Registration $registration, Session $session, SessionRuleSet $rules, PricingLevelDetails $level, bool $paid = false): PricingLevelChangeQuote|Refusal
    {
        $currency = $registration->price_currency;
        $nothing = new Money(0, $currency);
        if ($registration->without_charge) {
            return new PricingLevelChangeQuote([], $nothing, [], $nothing, null);
        }
        $person = Person::query()->whereKey($registration->person_id)->firstOrFail();
        $title = mb_substr($rules->title, 0, 200);
        $charge = RegistrationChecks::seatCharge($rules, $level, $this->checks->priceFor($person));
        $items = $charge->items($registration->public_id, $title, $nothing, $person->public_id);
        $lines = $this->reader->linesOf($registration);
        $payer = $this->payerOf($registration, $lines);
        [$code, $order] = $this->codeOf($registration);
        $priced = $this->quotes->quote(new PriceRequest($items, $this->today->today(), $payer->public_id, $code, $order));
        if ($priced instanceof Refusal && $code !== null) {
            // A code that stopped holding prices nothing off: the level is priced as it stands today.
            $priced = $this->quotes->quote(new PriceRequest($items, $this->today->today(), $payer->public_id));
        }
        if ($priced instanceof Refusal) {
            return $priced;
        }
        $standing = [];
        $figures = $lines === [] ? [] : $this->ledgerReader->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines));
        foreach ($lines as $line) {
            $standing[$line->type->value] = ($standing[$line->type->value] ?? $nothing)->plus(new Money($figures[$line->id]->standing(), $currency));
        }
        $toPay = [];
        $cost = $nothing;
        $back = [];
        $givenBack = $nothing;
        foreach ([InvoiceLineType::ClassSeat, InvoiceLineType::MaterialsFee] as $type) {
            $new = array_values(array_filter($priced, static fn (PricedLine $line): bool => $line->item->type === $type))[0] ?? null;
            $newTotal = $new === null ? $nothing : $new->total();
            $difference = $newTotal->minus($standing[$type->value] ?? $nothing);
            if ($difference->compareTo($nothing) > 0 && $new !== null && ! $paid) {
                // The difference before tax, in the proportion the new line's price bears to its total, so
                // the purchase prices it with the new line's own tax.
                $beforeTax = $new->total()->isZero() ? $difference : $difference->fraction($new->beforeTax()->amount, $new->total()->amount, Rounding::HalfUp);
                // The difference is of a price already discounted, so no discount comes off it again.
                $toPay[] = new DueItem($type, $registration->public_id, mb_substr('Change of option: '.$new->item->words, 0, 500), $beforeTax, taxClassKey: $new->item->taxClassKey, personId: $person->public_id, discountable: false);
                $cost = $cost->plus($difference);
            }
            if ($difference->compareTo($nothing) < 0) {
                $owed = $difference->negated();
                $givenBack = $givenBack->plus($owed);
                foreach ($this->spread($owed, array_values(array_filter($lines, static fn (InvoiceLine $line): bool => $line->type === $type)), $figures) as $lineKey => $amount) {
                    $back[$lineKey] = $amount;
                }
            }
        }
        if ($toPay !== []) {
            // What is paid is what the purchase will be priced at, so what is shown is what is charged.
            $quoted = $this->quotes->quote(new PriceRequest($toPay, $this->today->today(), $payer->public_id));
            if ($quoted instanceof Refusal) {
                return $quoted;
            }
            $cost = $nothing;
            foreach ($quoted as $line) {
                $cost = $cost->plus($line->total());
            }
        }

        return new PricingLevelChangeQuote($toPay, $cost, $back, $givenBack, $charge->seat ?? $nothing);
    }

    /**
     * An amount to give back spread over some lines of one type, the newest first, none given more than it
     * stands at.
     *
     * @param  Money  $amount  What goes back.
     * @param  list<InvoiceLine>  $lines  The lines, oldest first.
     * @param  array<int, LineFigures>  $figures  What each stands at, by row key.
     * @return array<int, int> By the lines' row keys, in minor units.
     */
    private function spread(Money $amount, array $lines, array $figures): array
    {
        $back = [];
        $left = $amount;
        foreach (array_reverse($lines) as $line) {
            $standing = new Money(max(0, $figures[$line->id]->standing()), $amount->currency);
            $part = $left->compareTo($standing) > 0 ? $standing : $left;
            if (! $part->isZero()) {
                $back[$line->id] = $part->amount;
                $left = $left->minus($part);
            }
        }

        return $back;
    }

    /**
     * What a payer's saved method is charged for a change that costs an amount: the amount, their credit
     * that comes off it taken off (PAY-32), as a change paid with the saved method holds it.
     *
     * @param  Person  $payer  The registration's payer.
     * @param  Money  $cost  What the change costs, tax included.
     */
    public function amountDueOf(Person $payer, Money $cost): Money
    {
        return $cost->minus(new Money($this->ledgerReader->creditApplied($payer, $cost->amount), $cost->currency));
    }

    /**
     * Who pays a registration: the payer of its first line's invoice, or whoever registered it, or its person.
     *
     * @param  Registration  $registration  The registration.
     * @param  list<InvoiceLine>  $lines  Its lines.
     */
    public function payerOf(Registration $registration, array $lines): Person
    {
        $invoice = $lines === [] ? null : Invoice::query()->whereKey($lines[0]->invoice_id)->first();
        $key = $invoice === null ? ($registration->registered_by_person_id ?? $registration->person_id) : $invoice->payer_person_id;

        return Person::query()->whereKey($key)->first() ?? Person::query()->whereKey($registration->person_id)->firstOrFail();
    }

    /**
     * The discount code a registration's call claimed, as typed, with the order that claimed it, so its own
     * use is not counted against the code's limits; nulls where the call claimed none, or let its use go.
     *
     * @param  Registration  $registration  The registration.
     * @return array{0: ?string, 1: ?ClaimingOrder}
     */
    private function codeOf(Registration $registration): array
    {
        $together = $registration->invoice_id === null ? [$registration->public_id] : Registration::query()->where('invoice_id', $registration->invoice_id)->pluck('public_id')->all();
        $claim = DiscountRedemption::query()->where('order_type', ClaimingOrderType::SessionRegistration->value)->whereIn('order_reference', $together)->whereNull('released_at')->orderBy('id')->first();
        $code = $claim === null ? null : DiscountCode::query()->whereKey($claim->discount_code_id)->value('code');

        return is_string($code) ? [$code, new ClaimingOrder(ClaimingOrderType::SessionRegistration, $claim->order_reference)] : [null, null];
    }
}
