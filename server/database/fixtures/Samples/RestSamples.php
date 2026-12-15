<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\SettingsReader;
use App\Enums\Items\IncludedUnitType;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Items\ItemTakenBy;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\People\ProfileFieldType;
use App\Enums\People\ProfileFieldVisibility;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Items\Item;
use App\Models\People\Person;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Documents\DocumentRepository;
use App\Services\Items\IncludedUnits;
use App\Services\Items\ItemPictures;
use App\Services\Items\Items;
use App\Services\Items\ItemUnits;
use App\Services\Items\ItemWaitlistReader;
use App\Services\Items\ItemWaitlists;
use App\Services\Items\RecurringItemReader;
use App\Services\Items\RecurringItems;
use App\Services\People\ProfileFields;
use App\Services\Pricing\DiscountCodes;
use App\Services\Reports\ReportDefinitions;
use App\Services\Reports\SavedViews;
use App\Support\ActedBy;
use App\Support\Api\Page as ListPage;
use App\Support\Api\PageRequest;
use App\Support\Documents\DocumentWriting;
use App\Support\Items\IncludedUnitInput;
use App\Support\Items\ItemChange;
use App\Support\Items\ItemPriceInput;
use App\Support\Items\ItemTake;
use App\Support\Items\NewItem;
use App\Support\Items\RecurringItemFilter;
use App\Support\Memberships\Money;
use App\Support\People\NewProfileField;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Pricing\NewDiscountCode;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\AgreementFixture;
use Database\Fixtures\RecurringItemFixture;

/**
 * The last chapter of the sample set: the rest of what an admin keeps. Three donations anyone may give to:
 * one of any amount, once or monthly, snacks at a set amount once, and drinks at a set amount once or
 * monthly. Two storage items, totes by the year and pallets by the month, each with its numbered units. At the real now every pallet is given to a member
 * in good standing, without charge, and the next few members wait for one on the waitlist, so the set has
 * a full service with people waiting. Totes include two units with each of the two Supporting plans, and
 * one member on a Supporting plan takes an included tote at the real now. A Shop steward role includes two
 * totes and an instructor certification one locker ({@see IncludedSourceSamples}). The table saw's certification
 * carries a procedure its steward wrote, its program a handout, and the laser cutter's orientation the laser safety
 * rules, signed by one of its registrants and not by another ({@see AttachedDocumentSamples}). The woodshop's safety
 * program lists three items, two of them sold only with the class ({@see ListedItemSamples}). Two donations and two storage items have a picture, a flat colour
 * made here. The liability waiver, whose second
 * version is published three months before the real now, when everyone who signed the first signs it
 * again, and the member agreement. The organization's profile fields. Six pages, one of them
 * retired and one given a second and a third version. Three discount codes: one live, one for an amount, one ended.
 * Four saved views of the lists of people and of memberships, the sample admin's, two in an order of their
 * list's and three shared. Each is found by its name or its key and made where it is not there.
 */
final readonly class RestSamples implements SampleChapter
{
    /** How long a service's holding stays in grace past its last paid day, in seconds: two weeks. */
    private const int ITEM_GRACE_SECONDS = 1_209_600;

    /** The service that is full, with people waiting, by its key in the set's words. */
    private const string FULL_ITEM = 'pallets';

    /** How many members wait for a unit of it. */
    private const int WAITING = 3;

    /** The item that includes units with plans, by its key in the set's words. */
    private const string INCLUDING_ITEM = 'totes';

    /** The plans it includes units with, by their keys in the set's words, and how many units each. */
    private const array INCLUDED_WITH = ['supporting' => 2, 'supportingYearly' => 2];

    /**
     * The items given a picture, by their keys in the set's words, each a flat colour made here, red,
     * green and blue, with nothing in it.
     */
    private const array PICTURES = ['giving' => [0x2F, 0x6F, 0xB3], 'drinks' => [0x3A, 0x9E, 0x8C], 'totes' => [0xD9, 0x8B, 0x2B], 'lockers' => [0x7A, 0x5C, 0xA8]];

    /**
     * @param  Items  $items  The services.
     * @param  ItemUnits  $units  Their units.
     * @param  ProfileFields  $fields  The profile fields.
     * @param  DocumentRepository  $documents  The documents.
     * @param  DiscountCodes  $codes  The discount codes.
     * @param  SavedViews  $views  The saved views.
     * @param  ReportDefinitions  $reports  The reports a view is of.
     * @param  PeopleSamples  $people  Signs the waiver's second version.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  RecurringItems  $holdings  Gives the full service's units.
     * @param  ItemWaitlists  $waitlists  Puts members on its waitlist.
     * @param  ItemWaitlistReader  $waitlist  Whether anyone waits for it already.
     * @param  MembershipStatuses  $statuses  Who is in good standing at the real now.
     * @param  ItemPictures  $pictures  Gives a few items a picture.
     * @param  IncludedUnits  $included  Which member has room for an included tote.
     * @param  RecurringItemReader  $reader  Whether anyone holds an included tote already.
     * @param  IncludedSourceSamples  $sources  The units included with a role and with a certification.
     * @param  AttachedDocumentSamples  $attachedDocuments  The documents a certification and a program carry.
     * @param  AgreementDocuments  $agreements  The version each agreement stands at.
     * @param  SampleAgreements  $sampleAgreements  Finds or makes the two agreements.
     * @param  AgreementFixture  $agreementFixture  Publishes the waiver's second version.
     * @param  ListedItemSamples  $listedItems  The items a program lists.
     * @param  AffiliationSamples  $affiliations  The affiliation types, the people with the student affiliation and their discount.
     * @param  ViolationSamples  $violations  The violation types and a few violations.
     */
    public function __construct(
        private Items $items,
        private ItemUnits $units,
        private AgreementDocuments $agreements,
        private SampleAgreements $sampleAgreements,
        private AgreementFixture $agreementFixture,
        private ProfileFields $fields,
        private DocumentRepository $documents,
        private DiscountCodes $codes,
        private SavedViews $views,
        private ReportDefinitions $reports,
        private PeopleSamples $people,
        private SettingsReader $settings,
        private RecurringItems $holdings,
        private ItemWaitlists $waitlists,
        private ItemWaitlistReader $waitlist,
        private MembershipStatuses $statuses,
        private ItemPictures $pictures,
        private IncludedUnits $included,
        private RecurringItemReader $reader,
        private IncludedSourceSamples $sources,
        private AttachedDocumentSamples $attachedDocuments,
        private ListedItemSamples $listedItems,
        private AffiliationSamples $affiliations,
        private ViolationSamples $violations,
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
        return $this->items($context) + $this->agreementsMade($context) + $this->fieldsMade() + $this->codesMade($context) + $this->viewsMade($context);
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
        foreach (AreaSamples::every(fn (PageRequest $page): ListPage|Refusal => $this->documents->every($page)) as $document) {
            $titles[$document->id] = $document;
        }
        $existing = [];
        foreach ($this->documents->currentOf(array_values($titles)) as $version) {
            $existing[$version->title] = true;
        }
        $made = [];
        foreach (SampleSetWords::PAGES as $key => [$title, $body, $audience, $retired]) {
            if (isset($existing[$title])) {
                continue;
            }
            $actions[] = new SampleAction($context->at(0.02), $this->key(), function () use ($context, $key, $title, $body, $audience, &$made): int {
                $made[$key] = self::accepted($this->documents->create(new DocumentWriting($title, $body), $this->audience($context, $audience), true, ActedBy::person($context->admin())));

                return 1;
            });
            if ($retired) {
                $actions[] = new SampleAction($context->at(0.4), $this->key(), function () use ($context, $key, &$made): int {
                    $this->documents->retire($made[$key], ActedBy::person($context->admin()), null);

                    return 0;
                });
            }
            if ($key === 'shopRules') {
                $actions[] = new SampleAction($context->at(0.3), $this->key(), function () use ($context, &$made): int {
                    $current = $this->documents->current($made['shopRules']);
                    self::accepted($this->documents->publish($made['shopRules'], new DocumentWriting($current->title, SampleSetWords::SHOP_RULES_SECOND), ActedBy::person($context->admin()), null, null));

                    return 0;
                });
                $actions[] = new SampleAction($context->at(0.7), $this->key(), function () use ($context, &$made): int {
                    $current = $this->documents->current($made['shopRules']);
                    self::accepted($this->documents->publish($made['shopRules'], new DocumentWriting($current->title, SampleSetWords::SHOP_RULES_THIRD), ActedBy::person($context->admin()), null, null));

                    return 0;
                });
            }
        }
        $placeAgreement = $context->agreements[SampleAgreements::WAIVER] ?? null;
        if ($placeAgreement !== null && $this->agreements->currentVersions([$placeAgreement])[$placeAgreement->id]->number === 1) {
            $at = CarbonImmutable::instance($context->now)->subMonthsNoOverflow(3)->toDateTimeImmutable();
            $actions[] = new SampleAction($at > $context->at(0.1) ? $at : $context->at(0.1), $this->key(), function () use ($context, $placeAgreement): int {
                $this->agreementFixture->publish($placeAgreement, (string) SampleSetWords::AGREEMENTS['liabilityWaiver'][2]);
                foreach (SampleRoster::of($context->size) as $sample) {
                    $person = $context->people[$sample->number] ?? null;
                    if ($person === null || ! isset($context->newPeople[$sample->number]) || (! $sample->isCovered() && ! $sample->takesSession) || ($sample->age < 18 && $sample->guardian === null)) {
                        continue;
                    }
                    $this->people->signNow($placeAgreement, $person, $sample->guardian === null ? null : ($context->people[$sample->guardian] ?? null));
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
        return $this->boardHoldingsBrought($context) + $this->fullItemMade($context) + $this->boardUnitsAdded() + $this->includedItemMade($context) + $this->sources->made($context) + $this->attachedDocuments->made($context) + $this->listedItems->made($context) + $this->affiliations->made($context) + $this->violations->made($context);
    }

    /**
     * The items: the donations anyone may give to, the items sold once, and the storage items with their
     * units and the units they include with plans.
     *
     * @param  SampleContext  $context  The load.
     */
    private function items(SampleContext $context): int
    {
        $named = [];
        foreach (AreaSamples::every(fn (PageRequest $page): ListPage|Refusal => $this->items->page($page, false)) as $item) {
            $named[$item->name] = $item;
        }
        $made = 0;
        foreach (SampleSetWords::DONATIONS as $key => [$name, $description, $prices]) {
            if (isset($named[$name])) {
                $made += $this->picture($named[$name], $key);

                continue;
            }
            $terms = [];
            foreach ($prices as [$term, $amount]) {
                $terms[] = new ItemPriceInput(ItemPriceTerm::from($term), $amount);
            }
            $donation = self::accepted($this->items->create(new NewItem($name, $terms, false, ItemTakenBy::Anyone, self::ITEM_GRACE_SECONDS, true, 30, $description, true)));
            $made += 1 + $this->picture($donation, $key);
        }
        foreach (SampleSetWords::SOLD_ONCE as [$name, $description, $price]) {
            if (isset($named[$name])) {
                continue;
            }
            self::accepted($this->items->create(new NewItem($name, [new ItemPriceInput(ItemPriceTerm::Once, $price)], false, ItemTakenBy::MembersInGoodStanding, 0, true, 30, $description)));
            $made++;
        }
        foreach (SampleSetWords::ITEMS as $key => [$name, $yearly, $monthly, $units, $where]) {
            if (isset($named[$name])) {
                $made += $this->picture($named[$name], $key) + $this->includedUnitsMade($context, $named[$name], $key);

                continue;
            }
            $terms = [];
            if ($monthly !== null) {
                $terms[] = new ItemPriceInput(ItemPriceTerm::Monthly, $monthly);
            }
            if ($yearly !== null) {
                $terms[] = new ItemPriceInput(ItemPriceTerm::Yearly, $yearly);
            }
            $item = self::accepted($this->items->create(new NewItem($name, $terms, true, ItemTakenBy::MembersInGoodStanding, self::ITEM_GRACE_SECONDS, true, 30)));
            $made += 1 + $this->picture($item, $key);
            for ($unit = 1; $unit <= $units; $unit++) {
                self::accepted($this->units->add($item, (string) $unit, $where));
                $made++;
            }
            $made += $this->includedUnitsMade($context, $item, $key);
        }

        return $made;
    }

    /**
     * Give the item that includes units its rows, one for each plan it includes units with, where it has
     * none, on any load.
     *
     * @param  SampleContext  $context  The load.
     * @param  Item  $item  The item, just made or found by its name.
     * @param  string  $key  Its key in the set's words.
     * @return int How many rows were made.
     */
    private function includedUnitsMade(SampleContext $context, Item $item, string $key): int
    {
        if ($key !== self::INCLUDING_ITEM || ! $this->included->isThere() || ($this->included->rowsOf([$item])[$item->id] ?? []) !== []) {
            return 0;
        }
        $rows = [];
        foreach (self::INCLUDED_WITH as $planKey => $units) {
            $plan = $context->plans[$planKey] ?? null;
            if ($plan !== null) {
                $rows[] = new IncludedUnitInput(IncludedUnitType::Plan, $plan->public_id, $units);
            }
        }
        if ($rows === []) {
            return 0;
        }
        self::accepted($this->items->change($item, new ItemChange(includedUnits: $rows)));

        return count($rows);
    }

    /**
     * One member on a Supporting plan takes an included tote at the real now, the first adult with room,
     * where nobody holds one yet and a tote is free.
     *
     * @param  SampleContext  $context  The load.
     * @return int One where a tote was taken, else nought.
     */
    private function includedItemMade(SampleContext $context): int
    {
        $name = SampleSetWords::ITEMS[self::INCLUDING_ITEM][0];
        $item = null;
        foreach (AreaSamples::every(fn (PageRequest $page): ListPage|Refusal => $this->items->page($page, false)) as $found) {
            if ($found->name === $name) {
                $item = $found;
            }
        }
        if (! $item instanceof Item || ! $this->included->isThere()) {
            return 0;
        }
        $term = $this->items->termsOf([$item])[$item->id][0] ?? null;
        $held = $this->reader->page(new RecurringItemFilter(itemKey: $item->id, included: true), new PageRequest(null, 1));
        // An item of the same name made outside the set, as on a site loaded before, may have no unit free.
        if (($this->included->rowsOf([$item])[$item->id] ?? []) === [] || $term === null || ! $held instanceof ListPage || $held->items !== [] || $this->waitlist->unheld($item) < 1) {
            return 0;
        }
        $today = $context->today();
        foreach (SampleRoster::of($context->size) as $sample) {
            $person = $context->people[$sample->number] ?? null;
            if ($person === null || $sample->age < 18 || $this->included->roomFor($item, $person, $today) === null) {
                continue;
            }
            self::accepted($this->holdings->take(new ItemTake($person, $term, $person, RecurringItemFixture::shown($this->holdings, $person, $term))));

            return 1;
        }

        return 0;
    }

    /**
     * Give an item its picture where the set gives it one and it has none, on any load, the first or a
     * later one: a flat colour, drawn here as a PNG of four by three, never a photograph. An item with a
     * picture is given nothing. A picture the stored files cannot keep now is left out, as a person's
     * photo is.
     *
     * @param  Item  $item  The item, just made or found by its name.
     * @param  string  $key  Its key in the set's words.
     * @return int One where it was given its picture, else nought.
     */
    private function picture(Item $item, string $key): int
    {
        $colour = self::PICTURES[$key] ?? null;
        if ($colour === null || $this->pictures->of([$item->id]) !== []) {
            return 0;
        }
        [$width, $height] = [400, 300];
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $row = "\0".str_repeat(pack('C3', ...$colour), $width);
        $picture = new \SplTempFileObject;
        $picture->fwrite("\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress(str_repeat($row, $height))).$chunk('IEND', ''));
        $picture->rewind();

        return is_array($this->pictures->add($item, $picture)) ? 1 : 0;
    }

    /**
     * Two holdings of the full service brought before its free units are given (SVC-14), so the units board
     * shows a unit in each state: one in grace, overdue, and one ended and to be cleared, within its days to
     * clear. Brought only while nobody waits for the service, so a later load leaves it as it is.
     *
     * @param  SampleContext  $context  The load.
     * @return int How many holdings were brought.
     */
    private function boardHoldingsBrought(SampleContext $context): int
    {
        $item = $this->fullItem();
        $term = $item === null ? null : ($this->items->termsOf([$item])[$item->id][0] ?? null);
        if ($item === null || $term === null || ($this->waitlist->lengthsOf([$item->id])[$item->id] ?? 0) > 0) {
            return 0;
        }
        $today = CarbonImmutable::instance($context->now);
        $adults = [];
        foreach (array_reverse(SampleRoster::of($context->size)) as $sample) {
            $person = $context->people[$sample->number] ?? null;
            if ($person !== null && $sample->age >= 18) {
                $adults[] = $person;
            }
        }
        $made = 0;
        // Overdue: paid through five days ago, inside its grace. To be cleared: paid through a month ago, its grace past.
        foreach ([[60, 5], [90, 30]] as $place => [$startedDaysAgo, $paidDaysAgo]) {
            $unit = $this->units->free($item)[0] ?? null;
            $person = $adults[$place] ?? null;
            if ($unit === null || $person === null) {
                break;
            }
            self::accepted($this->holdings->bring($person, $term, $unit, $today->subDays($startedDaysAgo)->format('Y-m-d'), $today->subDays($paidDaysAgo)->format('Y-m-d')));
            $made++;
        }

        return $made;
    }

    /**
     * Five more units of the full service, at a second place, once its waitlist is made (SVC-10, SVC-14): the
     * first offered to those waiting as they are added, the rest free, and the last retired, out of use. Added
     * only while the service has its first units alone.
     *
     * @return int How many units were added.
     */
    private function boardUnitsAdded(): int
    {
        $item = $this->fullItem();
        if ($item === null || ($this->waitlist->lengthsOf([$item->id])[$item->id] ?? 0) === 0 || ($this->units->countsOf([$item])[$item->id]['units'] ?? 0) !== SampleSetWords::ITEMS[self::FULL_ITEM][3]) {
            return 0;
        }
        $added = [];
        for ($number = SampleSetWords::ITEMS[self::FULL_ITEM][3] + 1; $number <= SampleSetWords::ITEMS[self::FULL_ITEM][3] + 5; $number++) {
            $added[] = self::accepted($this->units->add($item, (string) $number, SampleSetWords::SECOND_PALLET_PLACE));
        }
        self::accepted($this->units->retire($added[array_key_last($added)]));

        return 5;
    }

    /**
     * The full service, found by its name; null where it is not there.
     */
    private function fullItem(): ?Item
    {
        $name = SampleSetWords::ITEMS[self::FULL_ITEM][0];
        foreach (AreaSamples::every(fn (PageRequest $page): ListPage|Refusal => $this->items->page($page, false)) as $found) {
            if ($found->name === $name) {
                return $found;
            }
        }

        return null;
    }

    /**
     * The full service: each unit of it free at the real now given to a member in good standing without
     * charge, by the sample admin, and the next members put on its waitlist, the first of whom left it twice
     * and joined it again. A service someone waits for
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
        $statuses = $this->statuses->getStatusesNow($people);
        $members = array_values(array_filter($people, static fn (Person $person): bool => ($statuses[$person->id] ?? null) === MembershipStatus::Good));
        $made = 0;
        $free = $this->waitlist->unheld($item);
        foreach (array_splice($members, 0, $free) as $member) {
            self::accepted($this->holdings->take(new ItemTake($member, $term, $context->admin(), RecurringItemFixture::shown($this->holdings, $member, $term, true, true), true, true, 'A sample assignment.')));
            $made++;
        }
        $first = null;
        foreach (array_slice($members, 0, self::WAITING) as $member) {
            $entry = self::accepted($this->waitlists->join($item, $member));
            $first ??= [$member, $entry];
            $made++;
        }
        // The first to wait left the waitlist twice and joined it again, so their places show the ended ones.
        for ($again = 1; $first !== null && $again < self::WAITING; $again++) {
            $this->waitlists->leave($first[1], ActedBy::person($first[0]));
            $first = [$first[0], self::accepted($this->waitlists->join($item, $first[0]))];
            $made++;
        }

        return $made;
    }

    /**
     * The two agreements, each found by its title and its first text.
     *
     * @param  SampleContext  $context  The load.
     *
     * @throws \LogicException When an agreement refuses its sample value.
     */
    private function agreementsMade(SampleContext $context): int
    {
        $made = 0;
        foreach (array_keys(SampleSetWords::AGREEMENTS) as $key) {
            [$agreement, $new] = $this->sampleAgreements->found($key);
            $made += $new ? 1 : 0;
            $context->agreements[$key] = $agreement;
        }

        return $made;
    }

    /**
     * The organization's profile fields, one of each type, each found by its key.
     */
    private function fieldsMade(): int
    {
        $made = 0;
        foreach (SampleSetWords::PROFILE_FIELDS as $key => [$name, $type, $visibility, $inWebsiteDirectory, $choices]) {
            if ($this->fields->find($key) === null) {
                self::accepted($this->fields->create(new NewProfileField($key, $name, ProfileFieldVisibility::from($visibility), $inWebsiteDirectory, ProfileFieldType::from($type), $choices)));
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
        foreach (SampleSetWords::SAVED_VIEWS as [$report, $name, $standing, $sort, $shared]) {
            $definition = $this->reports->find($report);
            if ($definition === null || isset($there[$report.':'.$name])) {
                continue;
            }
            self::accepted($this->views->create($context->admin(), $definition, $name, null, ['status' => $standing], $sort, $shared));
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
     * @param  TAnswer|Refusal  $result  The answer.
     * @return TAnswer
     *
     * @throws \LogicException When it refused.
     */
    private static function accepted(mixed $result): mixed
    {
        if ($result instanceof Refusal) {
            throw new \LogicException("A sample was refused: {$result->devMessage}");
        }

        return $result;
    }
}
