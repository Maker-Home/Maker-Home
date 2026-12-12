<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\People\PersonRepository;
use App\Enums\Memberships\PlanTerm;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\People\PersonListing;
use App\Services\ShadowBilling\ShadowBillingRun;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\People\NewPerson;
use App\Support\People\PersonFilter;
use App\Support\Refusal;
use Database\Fixtures\ShadowBillingFixture;

/**
 * A chapter of the sample set: shadow billing to look at (docs/design.md MIG-15, MIG-40). A few invented
 * people whose monthly memberships the import source bills, and the last weeks of the walk, in which the
 * source renews each as its profile says and the shadow billing job runs every morning. So a development
 * site lists a charge that agrees, one whose amount differs, one taxed at the source, one the source
 * raised two days late, one the source never renewed and a renewal the source raised that nothing here
 * expected. A charge the source never renewed shows a difference only once a whole import has run after
 * its day, which a development site with no import source never does. The people are found by their
 * addresses, so a second load makes nothing.
 */
final readonly class ShadowBillingSamples implements SampleChapterOfManyPayers
{
    /** How many days before today the walk's shadow billing begins. */
    private const int DAYS = 40;

    /** The word every sample address holds. */
    private const string ADDRESS_WORD = '.sample@';

    /** What the source does at each person's renewal, by their made-up first name. */
    public const array PROFILES = [
        'Marisol' => 'agrees',
        'Thaddeus' => 'amount',
        'Priya' => 'tax',
        'Lorcan' => 'late',
        'Wren' => 'missing',
        'Odalys' => 'unexpected',
    ];

    /**
     * @param  PersonRepository  $people  Makes the people.
     * @param  PersonListing  $listing  Finds the people there already.
     * @param  ShadowBillingFixture  $shadow  The source's memberships and invoices.
     * @param  ShadowBillingRun  $run  The job's work.
     */
    public function __construct(
        private PersonRepository $people,
        private PersonListing $listing,
        private ShadowBillingFixture $shadow,
        private ShadowBillingRun $run,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'shadowBilling';
    }

    /**
     * What the chapter holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'memberships the import source bills, and shadow billing beside them';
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
     * The people and their memberships on the first day, then each morning's shadow billing and each
     * renewal at the source; none where the people are there already.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        $plan = self::monthlyPlan($context);
        $first = Term::addDays($context->today(), -self::DAYS);
        if ($plan === null || $context->dayOf($context->walkStart) > $first || $this->alreadyMade()) {
            return [];
        }
        /** @var array<string, array{0: Person, 1: Membership}> $made */
        $made = [];
        /** @var array<string, string> $due The day each membership's next term falls due, by name. */
        $due = [];
        $actions = [new SampleAction($context->morningOf($first), $this->key(), function () use ($plan, $first, &$made, &$due): int {
            foreach (self::PROFILES as $name => $profile) {
                $person = $this->people->create(new NewPerson(legalName: $name.' '.SampleSetWords::FAMILY_NAME, email: strtolower($name.'.'.SampleSetWords::FAMILY_NAME).'@'.SampleSetWords::EMAIL_DOMAIN));
                // The unexpected renewal's member is paid well ahead, so nothing here falls due for them.
                $through = $profile === 'unexpected' ? Term::addDays($first, 2 * self::DAYS) : Term::addDays($first, 2);
                $made[$name] = [$person, $this->shadow->sourceMembership($person, $plan, Term::addDays($first, -28), $through)];
                $due[$name] = Term::addDays($through, 1);
            }

            return 2 * count(self::PROFILES);
        })];
        $price = $plan->price_amount;
        $unexpectedOn = Term::addDays($context->today(), -10);
        for ($day = Term::addDays($first, 1); $day <= $context->today(); $day = Term::addDays($day, 1)) {
            $actions[] = new SampleAction($context->morningOf($day)->modify('+1 hour'), $this->key(), function () use (&$made, &$due, $day, $price, $unexpectedOn): int {
                $written = $this->run->work()['written'];

                return $written + $this->renewals($made, $due, $day, $price, $unexpectedOn);
            });
        }

        return $actions;
    }

    /**
     * Nothing as the load catches up.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        return 0;
    }

    /**
     * What the source raises on a day, after that morning's shadow billing: each renewal as each person's
     * profile says, and the next span it pays for.
     *
     * @param  array<string, array{0: Person, 1: Membership}>  $made  The people and their memberships, by name.
     * @param  array<string, string>  $due  The day each membership's next term falls due, by name; moved on by each renewal.
     * @param  string  $day  The day, `Y-m-d`.
     * @param  int  $price  The plan's price, in minor units.
     * @param  string  $unexpectedOn  The day the source raises the renewal nothing here expects, `Y-m-d`.
     * @return int How many records it made.
     */
    private function renewals(array $made, array &$due, string $day, int $price, string $unexpectedOn): int
    {
        $count = 0;
        foreach ($made as $name => [$person, $membership]) {
            $profile = self::PROFILES[$name];
            $raises = match ($profile) {
                'late' => Term::addDays($due[$name], 2) === $day,
                'missing' => false,
                'unexpected' => $day === $unexpectedOn,
                default => $due[$name] === $day,
            };
            if (! $raises) {
                continue;
            }
            $taxes = $profile === 'tax' ? [['Sales tax', 70000, intdiv($price * 7, 100)]] : [];
            $this->shadow->sourceRenewal($person, $day, $profile === 'amount' ? $price + 500 : $price, $taxes, true);
            $count++;
            if ($profile !== 'unexpected') {
                $from = $due[$name];
                $due[$name] = (new BillingDay($from))->monthsAfter($from, 1);
                $this->shadow->renewedAtSource($membership, $from, Term::addDays($due[$name], -1));
                $count++;
            }
        }

        return $count;
    }

    /**
     * Whether this chapter's people are there already.
     */
    private function alreadyMade(): bool
    {
        $email = strtolower(array_key_first(self::PROFILES).'.'.SampleSetWords::FAMILY_NAME).'@'.SampleSetWords::EMAIL_DOMAIN;
        $people = AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->listing->page(new PersonFilter([self::ADDRESS_WORD], true), $page));
        foreach ($this->people->getEmailsByPerson($people) as $point) {
            if (strtolower($point->value) === $email) {
                return true;
            }
        }

        return false;
    }

    /**
     * The first monthly plan for one person; null where the set has none.
     *
     * @param  SampleContext  $context  The load.
     */
    private static function monthlyPlan(SampleContext $context): ?Plan
    {
        foreach ($context->plans as $plan) {
            if ($plan->term === PlanTerm::Monthly && $plan->people_covered === 1) {
                return $plan;
            }
        }

        return null;
    }
}
