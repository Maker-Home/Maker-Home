<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\SettingsReader;
use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportOutcome;
use App\Enums\Imports\ImportStepPlace;
use App\Enums\Integrations\PluginReferenceType;
use App\Enums\Memberships\PlanTerm;
use App\Http\Requests\Memberships\PlanFields;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Plan;
use App\Services\Memberships\PlanService;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\ImportTally;
use App\Support\Imports\LineDetails;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewPlan;
use App\Support\Money\Currencies;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The plan here each of a source's plans maps to, and the plans a run makes for those no map entry and no
 * link names (MIG-2, MEM-3, ACC-16).
 *
 * The plan map an admin draws comes first ({@see ImportSettings::PLAN_MAP}): an entry that names a plan here
 * wins for that plan of the source; else the live link of the source's plan to a plan an earlier run made
 * gives it, and since a plan cannot be retired an admin who does not want a made plan names another in the
 * map, which then wins; else, on a run that writes and reads the source's plans, a plan is made from the
 * source's plan in a transaction of its own, through the memberships part, with its name and description,
 * its price for one term, a monthly or a yearly term, the people it covers, no grace, approval where the
 * source asks it, not offered to the public, and granting every area at every hour as a plan with no limits
 * does, and it is linked, a dry run making it inside the run's own transaction, which is rolled back. A
 * source's plan with no price or a price of nothing, since a free plan granting every area at every hour must
 * never appear by itself, a currency other than the organization's, a period a plan here cannot hold,
 * renewals on fixed dates or a bundle with no limit gives no plan, nor does one the memberships part refuses,
 * the reason handed to its memberships, which are listed as not placed with it. Each plan made is a line of
 * the run and is counted as made, a linked plan whose name or price at the source now differs is a difference
 * line, and for a whole run a linked plan gone from the source has its link ended and is listed once; the
 * import changes nothing of a plan once it is made.
 */
final readonly class PlanImport
{
    /** The longest name a plan takes. */
    private const int NAME_MAX = 100;

    /**
     * @param  PlanService  $plans  Finds the plans the map names, and makes plans.
     * @param  ImportLinks  $links  The links of the source's plans.
     * @param  SettingsReader  $settings  The plan map, and the organization's currency.
     * @param  ConnectionResolverInterface  $connections  Each plan's transaction. Its default connection is asked at each call.
     */
    public function __construct(
        private PlanService $plans,
        private ImportLinks $links,
        private SettingsReader $settings,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * The plans here a source's plans map to, by the source's id for each: those the map names and that
     * exist, then those a link names.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name, which the map is kept under.
     * @return array<string, Plan>
     */
    public function planMap(int $pluginId, string $sourceName): array
    {
        return $this->withLinks($pluginId, $this->handMap($sourceName));
    }

    /**
     * The plans the map names, with those a link names for the source's plans the map does not.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  array<string, Plan>  $plans  The plans the map names, by the source's id for each.
     * @return array<string, Plan>
     */
    private function withLinks(int $pluginId, array $plans): array
    {
        foreach ($this->links->linkedOfType($pluginId, ImportLinkType::Plan) as $reference => $planId) {
            if (! isset($plans[$reference])) {
                $plan = Plan::query()->whereKey($planId)->first();
                if ($plan !== null) {
                    $plans[$reference] = $plan;
                }
            }
        }

        return $plans;
    }

    /**
     * Map each of the source's plans a run read to a plan here, making those no map entry and no link
     * names, and say why each that has none has none.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name, which the map is kept under.
     * @param  list<ImportedRecord>  $records  The source's plans read; none where the source reads none or the run is a refresh.
     * @param  ImportTally  $tally  What the run has done.
     * @param  bool  $wholeSource  Whether the run read the whole source, so a linked plan gone from the source has its link ended.
     * @return array{0: array<string, Plan>, 1: array<string, string>} The plans here by the source's id for
     *                                                                 each, and the reason each source's plan
     *                                                                 read that has none has none.
     */
    public function placeAll(int $pluginId, string $sourceName, array $records, ImportTally $tally, bool $wholeSource): array
    {
        $hand = $this->handMap($sourceName);
        $map = $this->withLinks($pluginId, $hand);
        $reasons = [];
        $given = [];
        foreach ($records as $record) {
            $reference = $record->externalId;
            $given[] = $reference;
            if (isset($hand[$reference])) {
                continue;
            }
            if (isset($map[$reference])) {
                $this->compare($map[$reference], $record, $tally);

                continue;
            }
            $made = $this->make($pluginId, $record, $tally);
            if ($made instanceof Plan) {
                $map[$reference] = $made;
            } else {
                $reasons[$reference] = $made;
            }
        }
        if ($wholeSource && $records !== []) {
            foreach ($this->links->notAmong($pluginId, ImportLinkType::Plan, $given) as $gone) {
                $line = static fn (string $step, ?ImportStepPlace $stepAt = null): LineDetails => new LineDetails(recordType: PluginReferenceType::Plan, recordId: $gone->localId(), step: $step, stepAt: $stepAt);
                if (! $this->links->canEndGone()) {
                    $tally->difference(ImportTally::PLAN_TYPE, $gone->source_reference, PeopleImport::UPGRADE_PENDING, details: $line(SessionImport::UNTIL_UPGRADED));

                    continue;
                }
                // A plan has no retired state and is never deleted (MEM-3): the plan made stays, and its link alone ends.
                $this->connections->connection()->transaction(fn (): ImportLink => $this->links->end($gone, ImportLinkEnd::Gone));
                $tally->count(ImportOutcome::Unchanged);
                $tally->difference(ImportTally::PLAN_TYPE, $gone->source_reference, 'The source no longer gives this plan; the plan made from it stays, not offered to the public.', details: $line('Name another plan in the plan map for a record that still names it'));
            }
        }

        return [$map, $reasons];
    }

    /**
     * The plans the map names that exist, by the source's id for each.
     *
     * @param  string  $sourceName  The source's name, which the map is kept under.
     * @return array<string, Plan>
     */
    private function handMap(string $sourceName): array
    {
        $map = $this->settings->structured(ImportSettings::PLAN_MAP)[$sourceName] ?? [];
        $plans = [];
        foreach (is_array($map) ? $map : [] as $reference => $planId) {
            $plan = is_string($planId) ? $this->plans->find($planId) : null;
            if ($plan !== null) {
                $plans[(string) $reference] = $plan;
            }
        }

        return $plans;
    }

    /**
     * List a linked plan whose name or price at the source now differs from the plan's, once.
     *
     * @param  Plan  $plan  The plan the link names.
     * @param  ImportedRecord  $record  The source's plan.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function compare(Plan $plan, ImportedRecord $record, ImportTally $tally): void
    {
        $name = self::nameOf($record);
        $price = ImportFields::amount($record->fields, ImportFields::PLAN_PRICE);
        $currency = ImportFields::text($record->fields, ImportFields::CURRENCY);
        $differs = ($name !== null && $name !== $plan->name)
            || (is_int($price) && ($price !== $plan->price_amount || ($currency !== null && $currency !== $plan->price_currency)));
        if ($differs) {
            $differences = [];
            if ($name !== null && $name !== $plan->name) {
                $differences[] = ['field' => 'name', 'source' => $name, 'here' => $plan->name];
            }
            if (is_int($price) && ($price !== $plan->price_amount || ($currency !== null && $currency !== $plan->price_currency))) {
                $differences[] = ['field' => 'price', 'source' => LedgerAmounts::words(new Money($price, $currency ?? $plan->price_currency)), 'here' => LedgerAmounts::words(new Money($plan->price_amount, $plan->price_currency))];
            }
            $tally->difference(ImportTally::PLAN_TYPE, $record->externalId, "Its name or price at the source now differs from the plan made from it, {$plan->name}. The import changes nothing of a plan once it is made.", details: new LineDetails($name, null, PluginReferenceType::Plan, $plan->id, 'Change the plan here if it should follow', ImportStepPlace::Here, $differences));
        }
    }

    /**
     * Make a plan from a source's plan and link it, or say why none is made.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportedRecord  $record  The source's plan.
     * @param  ImportTally  $tally  What the run has done.
     * @return Plan|string The plan made; the reason, for its memberships, where none is.
     */
    private function make(int $pluginId, ImportedRecord $record, ImportTally $tally): Plan|string
    {
        $details = $this->getDetails($record);
        if (is_string($details)) {
            return $details;
        }
        $made = $this->connections->connection()->transaction(function () use ($pluginId, $record, $details): Plan|Refusal {
            $plan = $this->plans->create($details);
            if ($plan instanceof Plan) {
                $this->links->link($pluginId, ImportLinkType::Plan, $record->externalId, $plan->id);
            }

            return $plan;
        });
        if ($made instanceof Refusal) {
            return 'No plan is made from its plan at the source: '.$made->message;
        }
        $tally->count(ImportOutcome::Made);
        $tally->madePlan();
        $assumed = ($record->fields[ImportFields::PLAN_TERM_ASSUMED] ?? null) === true
            ? ' Its term is read as yearly because the source gave no count of years; confirm that the plan renews yearly.'
            : '';
        $term = $details->term === PlanTerm::Monthly ? 'month' : 'year';
        $tally->difference(ImportTally::PLAN_TYPE, $record->externalId, "A plan named {$made->name} was made from this plan and linked to it: ".self::priceWords($details->price)." a {$term}, with no grace, not offered to the public, and it grants every area at every hour to the members on it, as a plan with no limits does.{$assumed}", details: new LineDetails(self::nameOf($record), null, PluginReferenceType::Plan, $made->id, 'Set its grace, check its price, narrow what it grants, and offer it when it is right; to set it aside, name another plan in the plan map', ImportStepPlace::Here));

        return $made;
    }

    /**
     * The facts of the plan a source's plan makes, or why it makes none.
     *
     * @param  ImportedRecord  $record  The source's plan.
     * @return NewPlan|string The facts; the reason, for its memberships, where it makes none.
     */
    private function getDetails(ImportedRecord $record): NewPlan|string
    {
        $fields = $record->fields;
        $name = self::nameOf($record);
        $price = ImportFields::amount($fields, ImportFields::PLAN_PRICE);
        $currency = ImportFields::text($fields, ImportFields::CURRENCY);
        $ours = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        $term = match (ImportFields::text($fields, ImportFields::PLAN_TERM)) {
            ImportFields::TERM_MONTHLY => PlanTerm::Monthly,
            ImportFields::TERM_YEARLY => PlanTerm::Yearly,
            default => null,
        };
        $covered = $fields[ImportFields::PEOPLE_COVERED] ?? null;
        $reason = match (true) {
            $name === null => 'Its plan at the source has no name, so no plan is made from it.',
            ! is_int($price) || $price === 0 => 'Its plan at the source gives no price, or a price of nothing, so no plan is made from it. Make the plan here and name it in the plan map.',
            $price < 0 || $price > Money::LARGEST => 'Its plan at the source has a price a plan here cannot have, so no plan is made from it. Make the plan here and name it in the plan map.',
            $currency !== null && $currency !== $ours => "Its plan at the source is priced in {$currency}, not in the organization's currency, so no plan is made from it. Make the plan here and name it in the plan map.",
            $term === null => 'Its plan at the source renews at a period a plan here cannot have, only monthly or yearly, so no plan is made from it. Make the plan here and name it in the plan map.',
            ($fields[ImportFields::PLAN_RENEWS_FROM_JOIN] ?? null) === false => 'Its plan at the source renews on fixed dates of the year, which a plan here cannot do, so no plan is made from it. Make the plan here and name it in the plan map.',
            ! is_int($covered) || $covered < 1 || $covered > PlanFields::MOST_PEOPLE_COVERED => 'Its plan at the source covers a group of people with no limit a plan here can have, so no plan is made from it. Make the plan here and name it in the plan map.',
            default => null,
        };
        if ($reason !== null) {
            return $reason;
        }
        $description = ImportFields::text($fields, ImportFields::DESCRIPTION);
        $description = $description === null ? null : mb_substr(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $description) ?? '', 0, PlanFields::DESCRIPTION_MAX);

        return new NewPlan(
            name: $name,
            price: new Money($price, $ours),
            term: $term,
            peopleCovered: $covered,
            gracePeriodSeconds: 0,
            needsApproval: ($fields[ImportFields::NEEDS_APPROVAL] ?? null) === true,
            publicCanBuy: false,
            description: $description === '' ? null : $description,
            areaIds: [],
            hours: null,
        );
    }

    /**
     * A source's plan's name, trimmed and cut to the length a plan's name may have; null where it gives none.
     *
     * @param  ImportedRecord  $record  The source's plan.
     */
    private static function nameOf(ImportedRecord $record): ?string
    {
        $name = ImportFields::text($record->fields, ImportFields::NAME);

        return $name === null ? null : mb_substr($name, 0, self::NAME_MAX);
    }

    /**
     * An amount in words for an admin: its whole and its minor units, and its currency's code.
     *
     * @param  Money  $price  The amount.
     */
    private static function priceWords(Money $price): string
    {
        $decimals = Currencies::decimals($price->currency);
        $digits = str_pad((string) abs($price->amount), $decimals + 1, '0', STR_PAD_LEFT);
        $whole = $decimals === 0 ? $digits : substr($digits, 0, -$decimals);
        $minor = $decimals === 0 ? '' : '.'.substr($digits, -$decimals);

        return ($price->amount < 0 ? '-' : '').number_format((int) $whole, 0, '.', ',').$minor.' '.$price->currency;
    }
}
