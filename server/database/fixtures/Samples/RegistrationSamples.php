<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\Agreements\AgreementRepository;
use App\Contracts\People\PersonRepository;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Events\AgeLine;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventState;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\People\Person;
use App\Models\Registrations\EventWaitlistEntry;
use App\Models\Registrations\Registration;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Events\EventRepository;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\PaymentMethods;
use App\Services\People\PersonListing;
use App\Services\Registrations\Registrations;
use App\Services\Registrations\WaitlistReader;
use App\Services\Registrations\Waitlists;
use App\Support\ActedBy;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\NewRefund;
use App\Support\Ledger\RefundPart;
use App\Support\Memberships\Money;
use App\Support\People\NewPerson;
use App\Support\People\PersonFilter;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationAsk;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * The last chapter of the sample set: registrations for events (docs/design.md EVT-3, EVT-6, EVT-7), made
 * through the registrations part as an admin at the front desk makes them, so that every state the
 * calendar draws has data behind it.
 *
 * Ten people with a record and no membership are made once, each signing the waiver. Through the walk,
 * each past class of this load is registered for three days before it starts, by a believable number,
 * each priced seat's invoice paid as the set pays its dues; some are canceled two days before, in good
 * time, and given back what they paid, and one is canceled the morning of its class, after the deadline,
 * and given nothing back. At the real now, and again at each load after, the coming events are filled as
 * the set's words say: the next woodshop class to three seats left with the sample member among them, the
 * next laser class full with Ben among them, the next orientation full with three people waiting for a
 * seat, the first of whom left the waitlist twice and joined it again (the laser class asks a certification
 * the rest of the set does not hold, so nobody else can wait for it), the sample member on the last
 * woodshop class of the coming weeks, a child registered with their guardian where an age line asks it, and the rest part full. A load
 * counts the registrations each event holds and adds only what is missing, so a second load adds nothing
 * and a load weeks on fills the events that have come to be the next ones.
 *
 * For a coming event, a person with a saved card registers as themselves and the charge goes to their
 * card, as a person on the site would; anyone else, and every past class, is registered by the sample
 * admin with the invoice left to pay, and paid at once as the set pays its dues.
 * Every registration passes the checks of registering, so none is for a person an event's audience or
 * age lines shut out, and every count of seats is the server's.
 */
final readonly class RegistrationSamples implements SampleChapterOfManyPayers
{
    /** How long before a past class people register for it. */
    private const string REGISTERED_AHEAD = '-3 days';

    /** How long before a class a cancel in good time is made. */
    private const string CANCELED_EARLY = '-2 days';

    /** How long before a class the one late cancel is made. */
    private const string CANCELED_LATE = '-6 hours';

    /** The sample people registered only where named: the sample member and Ben. */
    private const array NAMED = ['Ada', 'Ben'];

    /** How many people wait for a seat at the full class. */
    private const int WAITING = 3;

    /** The addresses the people on the waitlist join from, each from a network of their own, all kept for documentation: this, their place on it, and `::1`. */
    private const string CALLER_ADDRESS = '2001:db8:5a:';

    /** The plugin the set's payments name, as its dues do. */
    private const string PLUGIN = 'SamplePayments';

    /**
     * @param  Registrations  $registrations  Registers and cancels.
     * @param  SampleEventsFound  $found  The events there already.
     * @param  PersonRepository  $people  Makes the registrants.
     * @param  PersonListing  $listing  Finds the registrants made before.
     * @param  AgreementDocuments  $agreementRepository  The waiver.
     * @param  AgreementRepository  $agreements  Records each registrant's signature.
     * @param  Ledger  $ledger  Pays each seat, and gives back a cancel's.
     * @param  LedgerReader  $reader  What an invoice owes, and its lines.
     * @param  ClockInterface  $clock  The moment, as the walk moves it.
     * @param  EventRepository  $events  An event's age lines and seats.
     * @param  PaymentMethods  $methods  Whether a person has a saved card.
     * @param  Waitlists  $waitlists  Puts people on the full class's waitlist.
     * @param  WaitlistReader  $waitlist  Who waits there already.
     */
    public function __construct(
        private Registrations $registrations,
        private SampleEventsFound $found,
        private PersonRepository $people,
        private PersonListing $listing,
        private AgreementDocuments $agreementRepository,
        private AgreementRepository $agreements,
        private Ledger $ledger,
        private LedgerReader $reader,
        private ClockInterface $clock,
        private EventRepository $events,
        private PaymentMethods $methods,
        private Waitlists $waitlists,
        private WaitlistReader $waitlist,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'registrations';
    }

    /**
     * What it holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'registrations for events, past and coming';
    }

    /**
     * Find the registrants, making those that are not there yet, each with the waiver signed.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        $word = '.'.SampleSetWords::REGISTRANT_WORD.'@';
        $found = [];
        $listed = AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->listing->page(new PersonFilter([$word], true), $page));
        $byKey = [];
        foreach ($listed as $person) {
            $byKey[$person->id] = $person;
        }
        foreach ($this->people->getEmailsByPerson($listed) as $key => $point) {
            $found[strtolower($point->value)] = $byKey[$key];
        }
        $placeAgreement = $context->agreements[SampleAgreements::WAIVER] ?? null;
        $made = 0;
        foreach (SampleSetWords::REGISTRANTS as $place => $name) {
            $email = strtolower($name).$word.SampleSetWords::EMAIL_DOMAIN;
            $person = $found[$email] ?? null;
            if ($person === null) {
                $person = $this->people->create(new NewPerson(
                    legalName: $name.' '.SampleSetWords::FAMILY_NAME,
                    dateOfBirth: CarbonImmutable::instance($this->clock->now())->subYears(22 + $place * 5)->subDays($place * 37)->toDateTimeImmutable(),
                    email: $email,
                ));
                if ($placeAgreement !== null) {
                    $version = $this->agreementRepository->currentVersions([$placeAgreement])[$placeAgreement->id];
                    self::accepted($this->agreements->recordSignature(new RecordSignatureRequest($version, $person, $person->display_name, AgreementSigningPlace::Portal)));
                }
                $made++;
            }
            $context->registrants[] = $person;
        }

        return $made;
    }

    /**
     * Register people for each past class of this load three days before it, cancel some of them in good
     * time and one late.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        $actions = [];
        $late = false;
        $index = 0;
        foreach ($context->planned as $row => $events) {
            $details = SampleSetWords::EVENTS[$row];
            if (($details['registration'] ?? 'none') !== EventRegistration::Here->value || ! is_string($details['course'] ?? null)) {
                continue;
            }
            foreach ($events as $event) {
                $key = $row.':'.$event->step;
                $at = $event->start()->modify(self::REGISTERED_AHEAD);
                if ($event->end() >= $context->now || $at < $context->walkStart) {
                    continue;
                }
                $index++;
                /** @var \ArrayObject<int, Registration> $made The registrations its act makes, which its cancels read. */
                $made = new \ArrayObject;
                $wanted = 2 + $event->step % 3;
                $actions[] = new SampleAction($at, $this->key(), function () use ($context, $key, $wanted, $made, $index): int {
                    $found = $context->events[$key] ?? null;
                    if ($found === null) {
                        return 0;
                    }
                    foreach ($this->fill($context, $found, $wanted, $this->candidates($context, [], $index)) as $registration) {
                        $made[] = $registration;
                    }

                    return count($made);
                });
                if ($index % 4 === 1) {
                    $actions[] = new SampleAction($event->start()->modify(self::CANCELED_EARLY), $this->key(), fn (): int => $this->cancel($context, $made, 0, SampleSetWords::REASONS['canceledEarly'], true));
                }
                if (! $late && $index % 4 === 2) {
                    $late = true;
                    $actions[] = new SampleAction($event->start()->modify(self::CANCELED_LATE), $this->key(), fn (): int => $this->cancel($context, $made, 0, SampleSetWords::REASONS['canceledLate'], false));
                }
            }
        }

        return $actions;
    }

    /**
     * Fill the coming events as the set's words say, adding only what each lacks.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $until = $context->now->modify('+'.($context->size->weeksAhead * 7).' days');
        $ada = $this->named($context, 'Ada');
        $ben = $this->named($context, 'Ben');
        $made = 0;
        $firstComing = [];
        foreach ($this->found->byTitle($context->categories) as $title => $list) {
            $row = self::rowOf($title);
            if ($row === null || ! isset(SampleSetWords::COMING_REGISTRATIONS[$row])) {
                continue;
            }
            $coming = array_values(array_filter($list, static fn (array $found): bool => $found['start'] > $now && $found['start'] < $until && $found['event']->state() === EventState::Published));
            if ($coming === []) {
                continue;
            }
            $next = $coming[0]['event'];
            $first = match ($row) {
                'woodshopSafety' => $ada === null ? [] : [$ada],
                'laserOrientation' => $ben === null ? [] : [$ben],
                default => [],
            };
            $made += count($this->fill($context, $next, $this->target($next, SampleSetWords::COMING_REGISTRATIONS[$row]), $this->candidates($context, $first, 0, $this->asksGuardian($next)), true));
            if (SampleSetWords::COMING_REGISTRATIONS[$row] === 'full') {
                $made += $this->waitlisted($context, $next);
            }
            if ($row === 'woodshopSafety' && $ada !== null && count($coming) > 1) {
                $made += count($this->fill($context, $coming[count($coming) - 1]['event'], 1, [[$ada, []]], true));
            }
            if ($row === 'woodshopSafety' || $row === SampleSetWords::RESTS_ON_WOODSHOP) {
                $firstComing[$row] = array_map(static fn (array $found): Event => $found['event'], $coming);
            }
        }
        if ($ada !== null && isset($firstComing['woodshopSafety'], $firstComing[SampleSetWords::RESTS_ON_WOODSHOP])) {
            $made += $this->restingOn($context, $ada, $firstComing['woodshopSafety'][0], $firstComing[SampleSetWords::RESTS_ON_WOODSHOP]);
        }

        return $made;
    }

    /**
     * Put people on a full class's waitlist, as each would join it on the site, the registrants first and
     * then the people by roster number, until {@see WAITING} wait for a seat; one the class refuses, such as
     * one registered already, is passed over.
     *
     * @param  SampleContext  $context  The load.
     * @param  Event  $event  The full class.
     * @return int How many joined.
     */
    private function waitlisted(SampleContext $context, Event $event): int
    {
        $waiting = count($this->waitlist->standingAt([$event->id])[$event->id] ?? []);
        $made = 0;
        $first = null;
        foreach ([...$context->registrants, ...array_values($context->people)] as $person) {
            if ($waiting >= self::WAITING) {
                break;
            }
            $entry = $this->waitlists->join($event, $person, null, 1, self::CALLER_ADDRESS.($waiting + 1).'::1');
            if ($entry instanceof EventWaitlistEntry) {
                $first ??= [$person, $entry];
                $waiting++;
                $made++;
            }
        }
        // The first to wait left the waitlist twice and joined it again, so their places show the ended ones.
        $first = $made === self::WAITING ? $first : null;
        for ($again = 1; $first !== null && $again < self::WAITING; $again++) {
            $this->waitlists->leave($first[1], ActedBy::person($first[0]));
            $entry = $this->waitlists->join($event, $first[0], null, 1, self::CALLER_ADDRESS.'1::1');
            if (! $entry instanceof EventWaitlistEntry) {
                break;
            }
            $first = [$first[0], $entry];
            $made++;
        }

        return $made;
    }

    /**
     * Register a person for the first of some later classes that starts after an earlier class ends, as
     * themselves, on the strength of their seat in the earlier one, whose course grants what the later
     * course requires (CERT-5). One registered for one of them already is left as they are.
     *
     * @param  SampleContext  $context  The load.
     * @param  Person  $person  The person, who holds a seat in the earlier class.
     * @param  Event  $earlier  The earlier class.
     * @param  list<Event>  $later  The later classes, the soonest first.
     * @return int How many registrations were made.
     */
    private function restingOn(SampleContext $context, Person $person, Event $earlier, array $later): int
    {
        $meetings = $this->events->meetingsOf([$earlier, ...$later]);
        $earlierMeetings = $meetings[$earlier->id] ?? [];
        $ends = $earlierMeetings === [] ? null : max(array_map(static fn (EventMeeting $meeting): \DateTimeImmutable => $meeting->ends_at->toDateTimeImmutable(), $earlierMeetings));
        if ($ends === null) {
            return 0;
        }
        foreach ($later as $event) {
            if (in_array($person->id, array_map(static fn (Registration $registration): int => $registration->person_id, $this->registrations->liveOf($event)), true)) {
                return 0;
            }
        }
        foreach ($later as $event) {
            $first = ($meetings[$event->id] ?? [])[0] ?? null;
            if ($first !== null && $first->starts_at->toDateTimeImmutable() > $ends) {
                return count($this->fill($context, $event, count($this->registrations->liveOf($event)) + 1, [[$person, []]], true));
            }
        }

        return 0;
    }

    /**
     * How many registrations an event is filled to.
     *
     * @param  Event  $event  The event.
     * @param  int|string  $wanted  A number, `full`, or `left:N`.
     */
    private function target(Event $event, int|string $wanted): int
    {
        $limit = $this->events->rulesOf($event)->seats;
        if (is_int($wanted)) {
            return $limit === null ? $wanted : min($wanted, $limit);
        }
        if ($wanted === 'full') {
            return $limit ?? 0;
        }

        return max(0, ($limit ?? 0) - (int) substr($wanted, 5));
    }

    /**
     * Register people for an event until it holds so many registrations not canceled, each as the sample
     * admin at the front desk, its invoice paid at once. A person a check refuses is passed over.
     *
     * @param  SampleContext  $context  The load.
     * @param  Event  $event  The event.
     * @param  int  $wanted  How many it is to hold.
     * @param  list<array{0: Person, 1: list<Person>}>  $candidates  Each person, with any child registered along, in the order they are asked.
     * @param  bool  $asThemselves  Whether a person with a saved card registers as themselves, paying from it as a person on the site does.
     * @return list<Registration> Those made.
     */
    private function fill(SampleContext $context, Event $event, int $wanted, array $candidates, bool $asThemselves = false): array
    {
        $live = $this->registrations->liveOf($event);
        $holding = array_map(static fn (Registration $registration): int => $registration->person_id, $live);
        $made = [];
        // Where the event offers several pricing levels, each person takes the next, so a roster holds a mix (EVT-43).
        $offered = $this->events->rulesOf($event)->offered();
        $turn = 0;
        foreach ($candidates as [$person, $children]) {
            if (count($live) + count($made) >= $wanted) {
                break;
            }
            $levels = [];
            for ($seat = 0; $seat <= count($children); $seat++) {
                $levels[] = count($offered) > 1 ? $offered[$turn++ % count($offered)]->id : null;
            }
            if (in_array($person->id, $holding, true) || count($live) + count($made) + 1 + count($children) > $wanted) {
                continue;
            }
            $result = $asThemselves && $this->methods->savedFor($person) !== null
                ? $this->registrations->register(new RegistrationAsk($event, $person, $children, $person, pricingLevelIds: $levels))
                : $this->registrations->register(new RegistrationAsk($event, $person, $children, $context->admin(), adminReason: SampleSetWords::REASONS['registered'], pricingLevelIds: $levels));
            if ($result instanceof Refusal) {
                continue;
            }
            foreach ($result->registrations as $registration) {
                $made[] = $registration;
                $holding[] = $registration->person_id;
            }
            $invoiceKey = $result->registrations[0]->invoice_id;
            if ($invoiceKey !== null && $result->charge === null) {
                $this->pay($context, $invoiceKey);
            }
        }

        return $made;
    }

    /**
     * Pay what is owed on a registration's invoice now, as the set pays its dues.
     *
     * @param  SampleContext  $context  The load.
     * @param  int  $invoiceKey  The invoice's row key.
     */
    private function pay(SampleContext $context, int $invoiceKey): void
    {
        $invoice = (new Invoice)->newQuery()->whereKey($invoiceKey)->firstOrFail();
        $view = $this->reader->view($invoice);
        $owed = $view->owed();
        if ($owed <= 0) {
            return;
        }
        $lines = array_values(array_filter($this->reader->linesOf($invoice), static fn (InvoiceLine $line): bool => $line->amount > 0));
        self::accepted($this->ledger->recordPayment(new NewPayment($view->payer, new Money($owed, $invoice->currency), LedgerPaymentMethod::Plugin, 'sample.'.$invoice->public_id, $context->dayOf(\DateTimeImmutable::createFromInterface($this->clock->now())), $lines, pluginId: self::PLUGIN)));
    }

    /**
     * Cancel one of the registrations an act made, as the sample admin, giving back what was paid where it
     * was canceled in good time.
     *
     * @param  SampleContext  $context  The load.
     * @param  \ArrayObject<int, Registration>  $made  The registrations of the act.
     * @param  int  $place  Which of them.
     * @param  string  $reason  Why.
     * @param  bool  $givesBack  Whether what was paid is given back.
     */
    private function cancel(SampleContext $context, \ArrayObject $made, int $place, string $reason, bool $givesBack): int
    {
        $registration = $made[$place] ?? null;
        if (! $registration instanceof Registration) {
            return 0;
        }
        $canceled = $this->registrations->cancel($registration, ActedBy::person($context->admin()), true, $reason);
        if ($canceled instanceof Refusal || ! $givesBack || $registration->invoice_id === null) {
            return 0;
        }
        $payment = (new Payment)->newQuery()->where('reference', 'sample.'.(new Invoice)->newQuery()->whereKey($registration->invoice_id)->value('public_id'))->first();
        if ($payment === null) {
            return 0;
        }
        $parts = [];
        foreach ($this->reader->paymentView($payment)->paid as $share) {
            if ($share->line->for_record === $registration->public_id && $share->amount > 0) {
                $parts[] = new RefundPart($share->line, $share->amount);
            }
        }
        if ($parts !== []) {
            self::accepted($this->ledger->refund(new NewRefund($payment, 'sample.refund.'.$registration->public_id, SampleSetWords::REASONS['refunded'], $parts, $context->admin())));
        }

        return 0;
    }

    /**
     * Who is asked to register, in order: those named first, then the sample people of the load but the two
     * registered only where named, then the registrants, turned by an offset so classes are not all taken by the same people; a young person
     * with a guardian in the load is asked along with that guardian.
     *
     * @param  SampleContext  $context  The load.
     * @param  list<Person>  $first  Those asked first.
     * @param  int  $offset  How far the rest are turned.
     * @param  bool  $guardiansFirst  Whether a guardian with their young person is asked before anyone, for an event whose age line asks a guardian.
     * @return list<array{0: Person, 1: list<Person>}>
     */
    private function candidates(SampleContext $context, array $first, int $offset, bool $guardiansFirst = false): array
    {
        $rest = [];
        $children = [];
        foreach (SampleRoster::of($context->size) as $sample) {
            $person = $context->people[$sample->number] ?? null;
            if ($person === null) {
                continue;
            }
            if (in_array($sample->firstName, self::NAMED, true)) {
                continue;
            }
            if ($sample->guardian !== null && $sample->age < 18 && isset($context->people[$sample->guardian])) {
                $children[$context->people[$sample->guardian]->id][] = $person;

                continue;
            }
            $rest[] = $person;
        }
        array_push($rest, ...$context->registrants);
        if ($rest !== []) {
            $turn = $offset % count($rest);
            $rest = [...array_slice($rest, $turn), ...array_slice($rest, 0, $turn)];
        }
        $asked = [];
        if ($guardiansFirst) {
            foreach ($rest as $person) {
                foreach ($children[$person->id] ?? [] as $child) {
                    $asked[] = [$person, [$child]];
                }
            }
        }
        foreach ([...$first, ...$rest] as $person) {
            if (isset($children[$person->id])) {
                foreach ($children[$person->id] as $child) {
                    $asked[] = [$person, [$child]];
                }
            }
            $asked[] = [$person, []];
        }

        return $asked;
    }

    /**
     * Whether an event's age lines ask some band to come with a guardian.
     *
     * @param  Event  $event  The event.
     */
    private function asksGuardian(Event $event): bool
    {
        return in_array(AgeLine::WithGuardian, $this->events->rulesOf($event)->whoCanCome->ageLines->all(), true);
    }

    /**
     * A sample person of the load by their first name; null where the load holds none.
     *
     * @param  SampleContext  $context  The load.
     * @param  string  $firstName  The name.
     */
    private function named(SampleContext $context, string $firstName): ?Person
    {
        foreach (SampleRoster::of($context->size) as $sample) {
            if ($sample->firstName === $firstName) {
                return $context->people[$sample->number] ?? null;
            }
        }

        return null;
    }

    /**
     * The row of the set's events with a title; null for none.
     *
     * @param  string  $title  The title.
     */
    private static function rowOf(string $title): ?string
    {
        foreach (SampleSetWords::EVENTS as $row => $details) {
            if ($details['title'] === $title) {
                return $row;
            }
        }

        return null;
    }

    /**
     * An answer that is not a refusal.
     *
     * @template T of object
     *
     * @param  T|Refusal  $result  The answer.
     * @return T
     *
     * @throws \LogicException When it is a refusal.
     */
    private static function accepted(object $result): object
    {
        if ($result instanceof Refusal) {
            throw new \LogicException("The sample registrations were refused: {$result->code->value}, {$result->devMessage}");
        }

        return $result;
    }
}
