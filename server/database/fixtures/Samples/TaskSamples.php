<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\Capabilities\DeliveryReport;
use App\Contracts\Capabilities\DeliveryReports;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\DeliveryReportType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\RateLimits\SecurityEventType;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Items\Item;
use App\Models\Items\RecurringItem;
use App\Models\Ledger\Payment;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Items\Items;
use App\Services\Items\ItemUnits;
use App\Services\Items\RecurringItems;
use App\Services\Ledger\Ledger;
use App\Services\Notifications\SuppressionListService;
use App\Services\RateLimits\SecurityEvents;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Items\ItemTake;
use App\Support\Ledger\NewPayment;
use App\Support\Memberships\Money;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\RecurringItemFixture;
use Illuminate\Database\ConnectionInterface;

/**
 * The chapter of the sample set that leaves work in the task lists an admin opens from the home page
 * (docs/design.md QUE-1 to QUE-4), each item made as the part itself makes one when the real session comes:
 *
 * - Expired services (SVC-4, SVC-6, SVC-15): lockers given by the sample admin without charge as the walk
 *   begins, and never paid for again, so each has expired with its unit held; and lockers brought as an import
 *   brings them, paid through eighty days before the real now, so each is past the day it was to be cleared
 *   by and stands in the task list.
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
 * counted only where none the task list still shows is. It touches nobody the set did not make. It keeps a
 * payment awaiting a decision for more than one payer, so the loader runs its writes each in its own
 * transaction ({@see SampleChapterOfManyPayers}).
 */
final readonly class TaskSamples implements SampleChapterOfManyPayers
{
    /** The lockers given and left to expire, by roster number: when, as a share of the walk; null for one brought, paid through {@see self::BROUGHT_PAID_DAYS_AGO} days before the real now. */
    private const array LOCKERS = [2 => null, 41 => 0.0, 15 => 0.0, 16 => null];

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

    /** How many days before the real now a locker brought was last paid through: past its grace and its days to clear. */
    private const int BROUGHT_PAID_DAYS_AGO = 80;

    /**
     * @param  Items  $items  Finds the lockers.
     * @param  RecurringItems  $holdings  Gives or brings each locker.
     * @param  ItemUnits  $units  The locker a holding brought holds.
     * @param  GuardianshipRepository  $guardianships  Takes a guardian off a young member's record.
     * @param  DeliveryReports  $deliveries  Takes the reports of the bounces.
     * @param  SuppressionListService  $doNotSend  Whether an address is listed already.
     * @param  SecurityEvents  $events  Counts the wrong passwords.
     * @param  AddressFingerprints  $fingerprints  The form a sign-in address is counted by.
     * @param  IntegrationKeyService  $keys  Makes the quiet keys.
     * @param  Ledger  $ledger  Keeps a payment as credit awaiting a decision.
     * @param  SettingsReader  $settings  The alert's numbers, and the organization's currency.
     * @param  ConnectionInterface  $database  Reads the counts the security events task list shows.
     */
    public function __construct(
        private Items $items,
        private RecurringItems $holdings,
        private ItemUnits $units,
        private GuardianshipRepository $guardianships,
        private DeliveryReports $deliveries,
        private SuppressionListService $doNotSend,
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
        return 'tasks';
    }

    /**
     * What the chapter holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'tasks on the task lists an admin opens';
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
        foreach (self::LOCKERS as $number => $share) {
            if (! isset($inSet[$number])) {
                continue;
            }
            $actions[] = $share === null
                ? new SampleAction($context->now, $this->key(), fn (): int => $this->bringLocker($context, $number))
                : new SampleAction($context->at($share)->modify('+1 hour'), $this->key(), fn (): int => $this->giveLocker($context, $number));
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
     * At the real now: the guardians taken off, the bounces, the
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
            if (in_array($sample->number, self::UNGUARDED, true) && $sample->guardian !== null && isset($context->people[$sample->guardian])) {
                $guardian = $context->people[$sample->guardian];
                $tied = array_filter($this->guardianships->getGuardians($person), static fn (Person $one): bool => $one->id === $guardian->id) !== [];
                if ($tied && $this->guardianships->remove($guardian, $person)) {
                    $made++;
                }
            }
            if (in_array($sample->number, self::BOUNCED, true) && $this->doNotSend->getReason($sample->email()) === null) {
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
        $item = $this->lockers();
        $term = $item === null ? null : ($this->items->termsOf([$item])[$item->id][0] ?? null);
        if ($person === null || $item === null || $term === null || (new RecurringItem)->newQuery()->where('item_id', $item->id)->where('holder_person_id', $person->id)->exists()) {
            return 0;
        }
        self::accepted($this->holdings->take(new ItemTake($person, $term, $context->admin(), RecurringItemFixture::shown($this->holdings, $person, $term, true, true), true, true, SampleSetWords::REASONS['lockerGiven'])));

        return 1;
    }

    /**
     * Bring a member a locker as an import brings one, paid through long enough ago that it is past the day it
     * was to be cleared by, where they hold none yet and a locker is free.
     *
     * @param  SampleContext  $context  The load.
     * @param  int  $number  The member's roster number.
     * @return int How many holdings it made.
     */
    private function bringLocker(SampleContext $context, int $number): int
    {
        $person = $context->people[$number] ?? null;
        $item = $this->lockers();
        $term = $item === null ? null : ($this->items->termsOf([$item])[$item->id][0] ?? null);
        $unit = $item === null ? null : ($this->units->free($item)[0] ?? null);
        if ($person === null || $item === null || $term === null || $unit === null || (new RecurringItem)->newQuery()->where('item_id', $item->id)->where('holder_person_id', $person->id)->exists()) {
            return 0;
        }
        $now = CarbonImmutable::instance($context->now);
        self::accepted($this->holdings->bring($person, $term, $unit, $now->subDays(self::BROUGHT_PAID_DAYS_AGO + 30)->format('Y-m-d'), $now->subDays(self::BROUGHT_PAID_DAYS_AGO)->format('Y-m-d')));

        return 1;
    }

    /**
     * The lockers, found by their name; null where they are not there.
     */
    private function lockers(): ?Item
    {
        $name = SampleSetWords::ITEMS['lockers'][0];
        foreach (self::every(fn (PageRequest $page): Page|Refusal => $this->items->page($page, false)) as $item) {
            if ($item->name === $name) {
                return $item;
            }
        }

        return null;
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
     * sessions task list shows none of them now.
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
     * @param  TAnswer|Refusal  $result  The answer.
     * @return TAnswer
     *
     * @throws \LogicException When it refused.
     */
    private static function accepted(mixed $result): mixed
    {
        if ($result instanceof Refusal) {
            throw new \LogicException("A sample task was refused: {$result->devMessage}");
        }

        return $result;
    }
}
