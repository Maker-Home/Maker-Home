<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\Capabilities\DeliveryReport;
use App\Contracts\Capabilities\DeliveryReports;
use App\Contracts\People\Guardianships;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\DeliveryReportType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\RateLimits\SecurityEventType;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Ledger\Payment;
use App\Models\People\Person;
use App\Models\Services\Service;
use App\Models\Services\ServiceHolding;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Ledger\Ledger;
use App\Services\Notifications\DoNotSendList;
use App\Services\PrintedCodes\PrintedCodes;
use App\Services\RateLimits\SecurityEvents;
use App\Services\Services\ServiceHoldings;
use App\Services\Services\Services;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Ledger\NewPayment;
use App\Support\Memberships\Money;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use App\Support\Services\ServiceTake;
use App\Support\System\SystemSettings;
use Illuminate\Database\ConnectionInterface;

/**
 * The chapter of the sample set that leaves work in the queues an admin opens from the home page
 * (docs/design.md QUE-1 to QUE-4), each item made as the part itself makes one when the real event comes:
 *
 * - Expired services (SVC-4, SVC-6): lockers given by the sample admin without charge, two months before
 *   the real now or as the walk begins, and never paid for again, so each has expired with its unit held.
 * - Leaving (MEM-19): the lapsed members who kept a printed code, or who hold one of those lockers.
 * - Guardian missing (AGE-8): the member of seventeen who joined alone, and two young members of
 *   households whose guardian was taken off their record.
 * - Unreachable (NTF-6): people with no number whose email bounced for good, as the transport reports it.
 * - Security events (SEC-28): a run of wrong passwords typed for a sample person's sign-in address from
 *   many places, and a run from one address kept for documentation, each as many as the alert asks.
 * - Gone quiet (INT-14): two keys expected to call every day, made ten days ago, that never called.
 * - Payments with no member (PAY-41): a payment kept as credit awaiting the treasurer's decision.
 *
 * A load makes what is not there: a holder of a locker, a person listed as not to be sent to, a person
 * with a code, a key of its name and a payment of its reference are left as they are; a guardian is taken
 * off only while the household's payer is the young member's guardian; and a run of wrong passwords is
 * counted only where none the queue still shows is. It touches nobody the set did not make.
 */
final readonly class QueueSamples implements SampleChapter
{
    /** The lockers given and left to expire, by roster number: when, as a share of the walk; null for two months before the real now. */
    private const array LOCKERS = [2 => 0.0, 41 => 0.0, 15 => null, 16 => null];

    /** The young members of households whose guardian was taken off their record, by roster number. */
    private const array UNGUARDED = [83, 89];

    /** The people whose email bounced for good, by roster number: none of them has a number. */
    private const array BOUNCED = [104, 107, 125];

    /** The person the wrong passwords were typed for, by roster number. */
    private const int GUESSED_AT = 1;

    /** The address, kept for documentation, a run of wrong passwords came from. */
    private const string GUESSING_ADDRESS = '2001:db8:5e::17';

    /** The people a payment of theirs is kept as credit awaiting a decision, by roster number. */
    private const array AWAITING = [3, 20];

    /** The amount of each such payment. */
    private const int AWAITING_AMOUNT = 4500;

    /** How many days ago the quiet keys were made. */
    private const int QUIET_FOR_DAYS = 10;

    /**
     * @param  Services  $services  Finds the lockers.
     * @param  ServiceHoldings  $holdings  Gives each locker.
     * @param  PrintedCodes  $codes  The printed codes of the lapsed members.
     * @param  Guardianships  $guardianships  Takes a guardian off a young member's record.
     * @param  DeliveryReports  $deliveries  Takes the reports of the bounces.
     * @param  DoNotSendList  $doNotSend  Whether an address is listed already.
     * @param  SecurityEvents  $events  Counts the wrong passwords.
     * @param  AddressFingerprints  $fingerprints  The form a sign-in address is counted by.
     * @param  IntegrationKeyService  $keys  Makes the quiet keys.
     * @param  Ledger  $ledger  Keeps a payment as credit awaiting a decision.
     * @param  SettingsReader  $settings  The alert's numbers, and the organization's currency.
     * @param  ConnectionInterface  $database  Reads the counts the security events queue shows.
     */
    public function __construct(
        private Services $services,
        private ServiceHoldings $holdings,
        private PrintedCodes $codes,
        private Guardianships $guardianships,
        private DeliveryReports $deliveries,
        private DoNotSendList $doNotSend,
        private SecurityEvents $events,
        private AddressFingerprints $fingerprints,
        private IntegrationKeyService $keys,
        private Ledger $ledger,
        private SettingsReader $settings,
        private ConnectionInterface $database,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'queues';
    }

    /**
     * What the chapter holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'items in the queues of work an admin opens';
    }

    /**
     * Nothing at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * The lockers given, each at its moment, and the quiet keys made ten days before the real now.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        $actions = [];
        $inSet = [];
        foreach (SampleRoster::of($context->size) as $sample) {
            $inSet[$sample->number] = true;
        }
        $twoMonths = $context->now->modify('-60 days');
        foreach (self::LOCKERS as $number => $share) {
            if (! isset($inSet[$number])) {
                continue;
            }
            $at = $share === null ? max($twoMonths, $context->at(0.0)) : $context->at($share);
            $actions[] = new SampleAction($at->modify('+1 hour'), $this->key(), fn (): int => $this->giveLocker($context, $number));
        }
        foreach (SampleSetWords::QUIET_KEYS as $name) {
            if ((new IntegrationKey)->newQuery()->where('name', $name)->whereNull('revoked_at')->exists()) {
                continue;
            }
            $actions[] = new SampleAction($context->now->modify('-'.self::QUIET_FOR_DAYS.' days'), $this->key(), function () use ($context, $name): int {
                $this->keys->make($name, [Permission::SystemJobView], null, SampleSetWords::QUIET_KEY_EVERY_SECONDS, $context->admin()->publicId());

                return 1;
            });
        }

        return $actions;
    }

    /**
     * At the real now: the codes the lapsed members kept, the guardians taken off, the bounces, the
     * wrong passwords and the payment kept awaiting a decision.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $made = 0;
        foreach (SampleRoster::of($context->size) as $sample) {
            $person = $context->people[$sample->number] ?? null;
            if ($person === null) {
                continue;
            }
            if ($sample->standing === SamplePerson::LAPSED && $sample->printedCode && $this->codesOf($person) === 0) {
                $this->codes->make($person, SampleSetWords::CODE_LABEL);
                $made++;
            }
            if (in_array($sample->number, self::UNGUARDED, true) && $sample->guardian !== null && isset($context->people[$sample->guardian])) {
                $guardian = $context->people[$sample->guardian];
                $tied = array_filter($this->guardianships->guardiansOf($person), static fn (Person $one): bool => $one->id === $guardian->id) !== [];
                if ($tied && $this->guardianships->remove($guardian, $person)) {
                    $made++;
                }
            }
            if (in_array($sample->number, self::BOUNCED, true) && $this->doNotSend->reasonFor($sample->email()) === null) {
                $this->deliveries->record(new DeliveryReport('sample-bounce-'.$person->public_id, DeliveryReportType::Bounced, $sample->email(), true, $context->now));
                $made++;
            }
            if (in_array($sample->number, self::AWAITING, true)) {
                $made += $this->keptAwaiting($context, $person);
            }
            if ($sample->number === self::GUESSED_AT) {
                $made += $this->guessed($context, SecurityEventType::WrongPasswordForAddress, $this->fingerprints->of($sample->email()));
                $made += $this->guessed($context, SecurityEventType::WrongPassword, self::GUESSING_ADDRESS);
            }
        }

        return $made;
    }

    /**
     * Give a member a locker without charge, as the sample admin does, where they hold none yet.
     *
     * @param  SampleContext  $context  The load.
     * @param  int  $number  The member's roster number.
     * @return int How many holdings it made.
     */
    private function giveLocker(SampleContext $context, int $number): int
    {
        $person = $context->people[$number] ?? null;
        $service = $this->lockers();
        $term = $service === null ? null : ($this->services->termsOf([$service])[$service->id][0] ?? null);
        if ($person === null || $service === null || $term === null || (new ServiceHolding)->newQuery()->where('service_id', $service->id)->where('holder_person_id', $person->id)->exists()) {
            return 0;
        }
        self::accepted($this->holdings->take(new ServiceTake($person, $term, $context->admin(), true, true, SampleSetWords::REASONS['lockerGiven'])));

        return 1;
    }

    /**
     * The lockers, found by their name; null where they are not there.
     */
    private function lockers(): ?Service
    {
        $name = SampleSetWords::SERVICES['lockers'][0];
        foreach (self::every(fn (PageRequest $page): Page|Refusal => $this->services->page($page, false)) as $service) {
            if ($service->name === $name) {
                return $service;
            }
        }

        return null;
    }

    /**
     * How many printed codes a person holds.
     *
     * @param  Person  $person  The person.
     */
    private function codesOf(Person $person): int
    {
        return count(self::every(fn (PageRequest $page): Page|Refusal => $this->codes->page($person, $page)));
    }

    /**
     * Keep a payment a person made at the front desk as credit awaiting the treasurer's decision, once.
     *
     * @param  SampleContext  $context  The load.
     * @param  Person  $person  Who paid.
     * @return int How many payments it made.
     */
    private function keptAwaiting(SampleContext $context, Person $person): int
    {
        $reference = 'sample.awaiting.'.$person->public_id;
        if ((new Payment)->newQuery()->where('reference', $reference)->exists()) {
            return 0;
        }
        $money = new Money(self::AWAITING_AMOUNT, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY));
        self::accepted($this->ledger->recordAwaitingDecision(new NewPayment($person, $money, LedgerPaymentMethod::Plugin, $reference, $context->today(), [], pluginId: 'SamplePayments', note: SampleSetWords::REASONS['awaitingDecision'], receipt: false)));

        return 1;
    }

    /**
     * Count a run of wrong passwords against one subject, as many as the alert asks, where the security
     * events queue shows none of them now.
     *
     * @param  SampleContext  $context  The load.
     * @param  SecurityEventType  $type  The type of refusal.
     * @param  string  $subject  What it is counted against.
     * @return int How many rows it made: one, or none.
     */
    private function guessed(SampleContext $context, SecurityEventType $type, string $subject): int
    {
        $least = max(1, $this->settings->integer(RateLimitSettings::alertAt($type)));
        $hours = max(1, $this->settings->integer(RateLimitSettings::SECURITY_ALERT_HOURS));
        $since = $context->now->modify('-'.$hours.' hours')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
        $shown = $this->database->table('security_events')->where('type', $type->value)->where('subject', $subject)->where('count', '>=', $least)->where('last_at', '>=', $since)->exists();
        if ($shown) {
            return 0;
        }
        for ($guess = 0; $guess < $least; $guess++) {
            $this->events->countRefusal($type, $subject);
        }

        return 1;
    }

    /**
     * Every item of a paged list.
     *
     * @template TItem
     *
     * @param  \Closure(PageRequest): (Page<TItem>|Refusal)  $page  Reads one page.
     * @return list<TItem>
     *
     * @throws \LogicException When the list refuses its own cursor.
     */
    private static function every(\Closure $page): array
    {
        $items = [];
        $cursor = null;
        do {
            $read = $page(new PageRequest($cursor, PageRequest::MAXIMUM_LIMIT));
            if ($read instanceof Refusal) {
                throw new \LogicException('A list refused its own cursor.');
            }
            array_push($items, ...$read->items);
            $cursor = $read->nextCursor;
        } while ($cursor !== null);

        return $items;
    }

    /**
     * What a part answered, where it did not refuse.
     *
     * @template TAnswer
     *
     * @param  TAnswer|Refusal  $answer  The answer.
     * @return TAnswer
     *
     * @throws \LogicException When it refused.
     */
    private static function accepted(mixed $answer): mixed
    {
        if ($answer instanceof Refusal) {
            throw new \LogicException("A sample queue item was refused: {$answer->devMessage}");
        }

        return $answer;
    }
}
