<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\SettingsReader;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Items\ItemTakenBy;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\Standing;
use App\Enums\People\ProfileFieldVisibility;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Items\Item;
use App\Models\Pages\Page;
use App\Models\People\Person;
use App\Services\Agreements\AgreementBook;
use App\Services\Items\Items;
use App\Services\Items\ItemUnits;
use App\Services\Items\ItemWaitlistReader;
use App\Services\Items\ItemWaitlists;
use App\Services\Items\RecurringItems;
use App\Services\Pages\PageBook;
use App\Services\People\ProfileFields;
use App\Services\Pricing\DiscountCodes;
use App\Services\Reports\ReportDefinitions;
use App\Services\Reports\SavedViews;
use App\Support\Agreements\NewAgreement;
use App\Support\Api\Page as ListPage;
use App\Support\Api\PageRequest;
use App\Support\Items\ItemPriceInput;
use App\Support\Items\ItemTake;
use App\Support\Items\NewItem;
use App\Support\Memberships\Money;
use App\Support\Pages\PageChange;
use App\Support\Pages\PageWriting;
use App\Support\People\NewProfileField;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Pricing\NewDiscountCode;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;

/**
 * The last chapter of the sample set: the rest of what an admin keeps. Three donations anyone may give to:
 * one of any amount, once or monthly, snacks at a set amount once, and drinks at a set amount once or
 * monthly. Two storage items, totes by the year and pallets by the month, each with its numbered units. At the real now every pallet is given to a member
 * in good standing, without charge, and the next few members wait for one on the waitlist, so the set has
 * a full service with people waiting. The liability waiver, whose second
 * version is published three months before the real now, when everyone who signed the first signs it
 * again, and the member agreement. The organization's three profile fields. Six pages, one of them
 * retired and one given a second version. Three discount codes: one live, one for an amount, one ended.
 * Four saved views of the lists of people and of memberships, the sample admin's. Each is found by its name
 * or its key and made where it is not there.
 */
final readonly class RestSamples implements SampleChapter
{
    /** How long a service's holding stays in grace past its last paid day, in seconds: two weeks. */
    private const int ITEM_GRACE_SECONDS = 1_209_600;

    /** The service that is full, with people waiting, by its key in the set's words. */
    private const string FULL_ITEM = 'pallets';

    /** How many members wait for a unit of it. */
    private const int WAITING = 3;

    /**
     * @param  Items  $items  The services.
     * @param  ItemUnits  $units  Their units.
     * @param  AgreementBook  $agreements  The agreements.
     * @param  ProfileFields  $fields  The profile fields.
     * @param  PageBook  $pages  The pages.
     * @param  DiscountCodes  $codes  The discount codes.
     * @param  SavedViews  $views  The saved views.
     * @param  ReportDefinitions  $reports  The reports a view is of.
     * @param  PeopleSamples  $people  Signs the waiver's second version.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  RecurringItems  $holdings  Gives the full service's units.
     * @param  ItemWaitlists  $waitlists  Puts members on its waitlist.
     * @param  ItemWaitlistReader  $waitlist  Whether anyone waits for it already.
     * @param  MembershipStandings  $standings  Who is in good standing at the real now.
     */
    public function __construct(
        private Items $items,
        private ItemUnits $units,
        private AgreementBook $agreements,
        private ProfileFields $fields,
        private PageBook $pages,
        private DiscountCodes $codes,
        private SavedViews $views,
        private ReportDefinitions $reports,
        private PeopleSamples $people,
        private SettingsReader $settings,
        private RecurringItems $holdings,
        private ItemWaitlists $waitlists,
        private ItemWaitlistReader $waitlist,
        private MembershipStandings $standings,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'rest';
    }

    /**
     * What the chapter holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'services, units, agreements, fields, pages, codes and views';
    }

    /**
     * Find or make the services, agreements, fields, pages, codes and views.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return $this->items() + $this->agreementsMade($context) + $this->fieldsMade() + $this->codesMade($context) + $this->viewsMade($context);
    }

    /**
     * The pages, made through the walk; the waiver's second version, three months before the real now,
     * signed again by everyone who signed the first.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        $actions = [];
        $titles = [];
        foreach (AreaSamples::every(fn (PageRequest $page): ListPage|Refusal => $this->pages->all($page)) as $page) {
            $titles[$page->id] = $page;
        }
        $existing = [];
        foreach ($this->pages->currentOf(array_values($titles)) as $version) {
            $existing[$version->title] = true;
        }
        $made = [];
        foreach (SampleSetWords::PAGES as $key => [$title, $body, $audience, $retired]) {
            if (isset($existing[$title])) {
                continue;
            }
            $actions[] = new SampleAction($context->at(0.02), $this->key(), function () use ($context, $key, $title, $body, $audience, &$made): int {
                $made[$key] = self::accepted($this->pages->create(new PageWriting($title, $body, $this->audience($context, $audience)), $context->admin()));

                return 1;
            });
            if ($retired) {
                $actions[] = new SampleAction($context->at(0.4), $this->key(), function () use ($context, $key, &$made): int {
                    $this->pages->retire($made[$key], $context->admin());

                    return 0;
                });
            }
            if ($key === 'shopRules') {
                $actions[] = new SampleAction($context->at(0.3), $this->key(), function () use ($context, &$made): int {
                    self::accepted($this->pages->change($made['shopRules'], new PageChange(body: SampleSetWords::SHOP_RULES_SECOND), $context->admin()));

                    return 0;
                });
            }
        }
        $waiver = $context->agreements['liabilityWaiver'] ?? null;
        if ($waiver !== null && $this->agreements->currentVersions([$waiver])[$waiver->id]->number === 1) {
            $at = CarbonImmutable::instance($context->now)->subMonthsNoOverflow(3)->toDateTimeImmutable();
            $actions[] = new SampleAction($at > $context->at(0.1) ? $at : $context->at(0.1), $this->key(), function () use ($context, $waiver): int {
                $this->agreements->publish($waiver, (string) SampleSetWords::AGREEMENTS['liabilityWaiver'][2]);
                foreach (SampleRoster::of($context->size) as $sample) {
                    $person = $context->people[$sample->number] ?? null;
                    if ($person === null || ! isset($context->newPeople[$sample->number]) || (! $sample->isCovered() && ! $sample->takesClass) || ($sample->age < 18 && $sample->guardian === null)) {
                        continue;
                    }
                    $this->people->signNow($waiver, $person, $sample->guardian === null ? null : ($context->people[$sample->guardian] ?? null));
                }

                return 0;
            });
        }

        return $actions;
    }

    /**
     * Nothing here follows the clock.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        return $this->fullItemMade($context);
    }

    /**
     * The items: the donations anyone may give to, the items sold once, and the storage items with their
     * units.
     */
    private function items(): int
    {
        $named = [];
        foreach (AreaSamples::every(fn (PageRequest $page): ListPage|Refusal => $this->items->page($page, false)) as $item) {
            $named[$item->name] = true;
        }
        $made = 0;
        foreach (SampleSetWords::DONATIONS as [$name, $description, $prices]) {
            if (isset($named[$name])) {
                continue;
            }
            $terms = [];
            foreach ($prices as $term => $amount) {
                $terms[] = new ItemPriceInput(ItemPriceTerm::from($term), $amount);
            }
            self::accepted($this->items->create(new NewItem($name, $terms, false, ItemTakenBy::Anyone, self::ITEM_GRACE_SECONDS, true, $description, true)));
            $made++;
        }
        foreach (SampleSetWords::SOLD_ONCE as [$name, $description, $price]) {
            if (isset($named[$name])) {
                continue;
            }
            self::accepted($this->items->create(new NewItem($name, [new ItemPriceInput(ItemPriceTerm::Once, $price)], false, ItemTakenBy::MembersInGoodStanding, 0, true, $description)));
            $made++;
        }
        foreach (SampleSetWords::ITEMS as [$name, $yearly, $monthly, $units, $where]) {
            if (isset($named[$name])) {
                continue;
            }
            $terms = [];
            if ($monthly !== null) {
                $terms[] = new ItemPriceInput(ItemPriceTerm::Monthly, $monthly);
            }
            if ($yearly !== null) {
                $terms[] = new ItemPriceInput(ItemPriceTerm::Yearly, $yearly);
            }
            $item = self::accepted($this->items->create(new NewItem($name, $terms, true, ItemTakenBy::MembersInGoodStanding, self::ITEM_GRACE_SECONDS, true)));
            $made++;
            for ($unit = 1; $unit <= $units; $unit++) {
                self::accepted($this->units->add($item, (string) $unit, $where));
                $made++;
            }
        }

        return $made;
    }

    /**
     * The full service: each unit of it free at the real now given to a member in good standing without
     * charge, by the sample admin, and the next members put on its waitlist. A service someone waits for
     * already is left as it is.
     *
     * @param  SampleContext  $context  The load.
     * @return int How many holdings and entries were made.
     */
    private function fullItemMade(SampleContext $context): int
    {
        $name = SampleSetWords::ITEMS[self::FULL_ITEM][0];
        $item = null;
        foreach (AreaSamples::every(fn (PageRequest $page): ListPage|Refusal => $this->items->page($page, false)) as $found) {
            if ($found->name === $name) {
                $item = $found;
            }
        }
        if (! $item instanceof Item || ($this->waitlist->lengthsOf([$item->id])[$item->id] ?? 0) > 0) {
            return 0;
        }
        $term = $this->items->termsOf([$item])[$item->id][0] ?? null;
        if ($term === null) {
            return 0;
        }
        $people = [];
        foreach (SampleRoster::of($context->size) as $sample) {
            $person = $context->people[$sample->number] ?? null;
            if ($person !== null && $sample->age >= 18) {
                $people[] = $person;
            }
        }
        $standings = $this->standings->peopleNow($people);
        $members = array_values(array_filter($people, static fn (Person $person): bool => ($standings[$person->id] ?? null) === Standing::Good));
        $made = 0;
        $free = $this->waitlist->unheld($item);
        foreach (array_splice($members, 0, $free) as $member) {
            self::accepted($this->holdings->take(new ItemTake($member, $term, $context->admin(), true, true, 'A sample assignment.')));
            $made++;
        }
        foreach (array_slice($members, 0, self::WAITING) as $member) {
            self::accepted($this->waitlists->join($item, $member));
            $made++;
        }

        return $made;
    }

    /**
     * The two agreements, each found by its key.
     *
     * @param  SampleContext  $context  The load.
     */
    private function agreementsMade(SampleContext $context): int
    {
        $made = 0;
        foreach (SampleSetWords::AGREEMENTS as $key => [$name, $text]) {
            $agreement = $this->agreements->find($key);
            if ($agreement === null) {
                $agreement = self::accepted($this->agreements->create(new NewAgreement($key, $name, $text, false, null)));
                $made++;
            }
            $context->agreements[$key] = $agreement;
        }

        return $made;
    }

    /**
     * The organization's profile fields, each found by its key.
     */
    private function fieldsMade(): int
    {
        $made = 0;
        foreach (SampleSetWords::PROFILE_FIELDS as $key => [$name, $visibility, $inDirectory]) {
            if ($this->fields->find($key) === null) {
                self::accepted($this->fields->create(new NewProfileField($key, $name, ProfileFieldVisibility::from($visibility), $inDirectory)));
                $made++;
            }
        }

        return $made;
    }

    /**
     * The three discount codes, each found by its text.
     *
     * @param  SampleContext  $context  The load.
     */
    private function codesMade(SampleContext $context): int
    {
        $there = [];
        foreach (AreaSamples::every(fn (PageRequest $page): ListPage|Refusal => $this->codes->page($page)) as $code) {
            $there[$code->code] = true;
        }
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        $start = $context->dayOf($context->walkStart);
        $made = 0;
        foreach (SampleSetWords::DISCOUNT_CODES as $type => [$text, $words]) {
            if (isset($there[$text])) {
                continue;
            }
            $code = match ($type) {
                'live' => new NewDiscountCode($text, $words, InvoiceLineType::ClassSeat, null, 100000),
                'amount' => new NewDiscountCode($text, $words, null, new Money(500, $currency), null),
                default => new NewDiscountCode($text, $words, null, null, 250000, startsOn: $start, endsOn: CarbonImmutable::parse($start)->addDays(30)->format('Y-m-d')),
            };
            self::accepted($this->codes->create($code));
            $made++;
        }

        return $made;
    }

    /**
     * The sample admin's saved views, each found by its name.
     *
     * @param  SampleContext  $context  The load.
     */
    private function viewsMade(SampleContext $context): int
    {
        $there = [];
        foreach (AreaSamples::every(fn (PageRequest $page): ListPage|Refusal => $this->views->page($context->admin(), $page)) as $view) {
            $there[$view->report_key.':'.$view->name] = true;
        }
        $made = 0;
        foreach (SampleSetWords::SAVED_VIEWS as [$report, $name, $standing]) {
            $definition = $this->reports->find($report);
            if ($definition === null || isset($there[$report.':'.$name])) {
                continue;
            }
            self::accepted($this->views->create($context->admin(), $definition, $name, null, ['standing' => $standing]));
            $made++;
        }

        return $made;
    }

    /**
     * Who a page is for: everyone, the members in good standing or grace, or the holders of a starting role.
     *
     * @param  SampleContext  $context  The load.
     * @param  string  $audience  `everyone`, `members`, or a starting role's key.
     */
    private function audience(SampleContext $context, string $audience): ?PeopleSetChoice
    {
        return match ($audience) {
            'everyone' => null,
            'members' => new PeopleSetChoice(PeopleSetKey::GoodStandingOrGrace),
            default => isset($context->roles[$audience]) ? new PeopleSetChoice(PeopleSetKey::RoleHolders, $context->roles[$audience]->public_id) : null,
        };
    }

    /**
     * What a service answered, where it did not refuse.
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
            throw new \LogicException("A sample was refused: {$answer->devMessage}");
        }

        return $answer;
    }
}
