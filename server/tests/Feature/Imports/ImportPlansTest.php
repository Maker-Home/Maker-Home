<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Notifications\Notifier;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportStepPlace;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PluginReferenceType;
use App\Enums\Memberships\PlanTerm;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Imports\ImportRecordsMadeNotices;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\Imports\ImportFields;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\Notifications\NotificationTarget;
use App\Support\Permissions\StartingRoles;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * A source's plans become plans here where no map entry and no link names them, and a run that made any tells each
 * holder of the Membership role (MIG-2, MIG-3, MIG-22, ACC-16).
 */
final class ImportPlansTest extends ImportsTestCase
{
    private RecordingNotifier $notifier;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(SystemSettings::ORGANIZATION_CURRENCY, 'USD');
        $this->notifier = new RecordingNotifier;
        $this->swap(Notifier::class, $this->notifier);
    }

    public function test_a_level_the_map_does_not_name_becomes_a_plan_and_its_memberships_are_placed_in_the_same_run(): void
    {
        $source = $this->source(['readsPlans']);
        $name = 'Monthly member '.$this->tail();
        $this->held->hold(
            $source->name(),
            self::level('lv1', $name, 5000, ImportFields::TERM_MONTHLY, [ImportFields::DESCRIPTION => 'One adult, every day.', ImportFields::NEEDS_APPROVAL => true]),
            self::personRecord('p1', 'Pine Sample'),
            self::membershipRecord('m1', 'p1', 'lv1', $this->day(-10), $this->day(20), 'good'),
        );

        $run = $this->importFrom($source);

        $this->assertNull($run->failure);
        $plan = $this->madeFor($source, 'lv1');
        $this->assertSame([$name, 5000, 'USD', PlanTerm::Monthly, 1, 0, true, false, 'One adult, every day.'], [$plan->name, $plan->price_amount, $plan->price_currency, $plan->term, $plan->people_covered, $plan->grace_period_seconds, $plan->needs_approval, $plan->public_can_buy, $plan->description]);
        $this->assertSame([0, 0], [DB::table('plan_areas')->where('plan_id', $plan->id)->count(), DB::table('plan_hours')->where('plan_id', $plan->id)->count()], 'It grants every area at every hour.');
        $membership = $this->linkedMembership($source, 'm1');
        $this->assertSame($plan->id, $membership->plan_id, 'The membership on it is placed in the same run.');
        $plans = $this->rows('plans');

        $again = $this->importFrom($source);

        $this->assertSame($plans, $this->rows('plans'), 'A second run makes nothing more.');
        $this->assertSame(0, $again->madeCount);
    }

    public function test_a_level_a_plan_cannot_hold_makes_none_and_its_memberships_are_listed_with_why(): void
    {
        $source = $this->source(['readsPlans']);
        $this->held->hold(
            $source->name(),
            self::level('free', 'Free '.$this->tail(), null, ImportFields::TERM_MONTHLY),
            self::level('zero', 'Zero '.$this->tail(), 0, ImportFields::TERM_MONTHLY),
            self::level('euro', 'Euro '.$this->tail(), 4000, ImportFields::TERM_MONTHLY, [ImportFields::CURRENCY => 'EUR']),
            self::level('quarter', 'Quarter '.$this->tail(), 9000, 'quarterly'),
            self::level('twoyears', 'Two years '.$this->tail(), 90000, 'everyNYears'),
            self::level('fixed', 'Fixed '.$this->tail(), 9000, ImportFields::TERM_YEARLY, [ImportFields::PLAN_RENEWS_FROM_JOIN => false]),
            self::level('bundle', 'Bundle '.$this->tail(), 9000, ImportFields::TERM_YEARLY, [ImportFields::PEOPLE_COVERED => null]),
            self::personRecord('q1', 'Quince Sample'),
            self::membershipRecord('free:q1', 'q1', 'free', $this->day(-10), $this->day(20)),
            self::membershipRecord('zero:q1', 'q1', 'zero', $this->day(-10), $this->day(20)),
            self::membershipRecord('euro:q1', 'q1', 'euro', $this->day(-10), $this->day(20)),
            self::membershipRecord('quarter:q1', 'q1', 'quarter', $this->day(-10), $this->day(20)),
            self::membershipRecord('twoyears:q1', 'q1', 'twoyears', $this->day(-10), $this->day(20)),
            self::membershipRecord('fixed:q1', 'q1', 'fixed', $this->day(-10), $this->day(20)),
            self::membershipRecord('bundle:q1', 'q1', 'bundle', $this->day(-10), $this->day(20)),
        );
        $plans = $this->rows('plans');

        $run = $this->importFrom($source);

        $this->assertSame($plans, $this->rows('plans'), 'No plan is invented.');
        $reasons = [];
        foreach ($this->notPlacedOf($run) as $line) {
            $reasons[$line->sourceReference] = $line->reason;
        }
        $this->assertSame([
            'free:q1' => 'Its plan at the source gives no price, or a price of nothing, so no plan is made from it. Make the plan here and name it in the plan map.',
            'zero:q1' => 'Its plan at the source gives no price, or a price of nothing, so no plan is made from it. Make the plan here and name it in the plan map.',
            'euro:q1' => "Its plan at the source is priced in EUR, not in the organization's currency, so no plan is made from it. Make the plan here and name it in the plan map.",
            'quarter:q1' => 'Its plan at the source renews at a period a plan here cannot have, only monthly or yearly, so no plan is made from it. Make the plan here and name it in the plan map.',
            'twoyears:q1' => 'Its plan at the source renews at a period a plan here cannot have, only monthly or yearly, so no plan is made from it. Make the plan here and name it in the plan map.',
            'fixed:q1' => 'Its plan at the source renews on fixed dates of the year, which a plan here cannot do, so no plan is made from it. Make the plan here and name it in the plan map.',
            'bundle:q1' => 'Its plan at the source covers a group of people with no limit a plan here can have, so no plan is made from it. Make the plan here and name it in the plan map.',
        ], $reasons);
    }

    public function test_a_hand_entry_wins_over_the_link_so_the_made_plan_takes_no_membership_from_then_on(): void
    {
        $source = $this->source(['readsPlans']);
        $this->held->hold($source->name(), self::level('lv2', 'Yearly '.$this->tail(), 50000, ImportFields::TERM_YEARLY), self::personRecord('r1', 'Rue Sample'));
        $this->importFrom($source);
        $made = $this->madeFor($source, 'lv2');
        $chosen = $this->memberships->plan();
        $this->mapPlans($source, ['lv2' => $chosen]);
        $this->held->hold($source->name(), self::membershipRecord('m2', 'r1', 'lv2', $this->day(-5), $this->day(300)));

        $this->importFrom($source);

        $this->assertSame($chosen->id, $this->linkedMembership($source, 'm2')->plan_id, 'The plan the map names takes the membership.');
        $this->assertSame(0, $this->stored(Membership::class)->where('plan_id', $made->id)->count(), 'The made plan takes none.');
    }

    public function test_a_made_plan_is_listed_with_what_it_grants_and_a_level_that_now_differs_is_a_difference(): void
    {
        $source = $this->source(['readsPlans']);
        $name = 'Annual '.$this->tail();
        $this->held->hold($source->name(), self::level('lv3', $name, 36000, ImportFields::TERM_YEARLY, [ImportFields::PLAN_TERM_ASSUMED => true]));

        $run = $this->importFrom($source);

        $this->assertSame(1, $run->madeCount);
        $this->assertContains(['plans', 'lv3', "A plan named {$name} was made from this plan and linked to it: 360.00 USD a year, with no grace, not offered to the public, and it grants every area at every hour to the members on it, as a plan with no limits does. Its term is read as yearly because the source gave no count of years; confirm that the plan renews yearly.", null], $this->differencesOf($run));
        $this->assertSame(['Set its grace, check its price, narrow what it grants, and offer it when it is right; to set it aside, name another plan in the plan map', 'here'], $this->stepOf($run, 'plans', 'lv3'));
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::level('lv3', $name, 40000, ImportFields::TERM_YEARLY));

        $again = $this->importFrom($source);

        $this->assertContains(['plans', 'lv3', "Its name or price at the source now differs from the plan made from it, {$name}. The import changes nothing of a plan once it is made.", null], $this->differencesOf($again));
        $plan = $this->madeFor($source, 'lv3');
        $this->assertSame(36000, $plan->price_amount, 'The plan is changed no more.');
        $line = $this->entryOf($again, 'plans', 'lv3');
        $words = static fn (int $amount): string => LedgerAmounts::words(new Money($amount, $plan->price_currency));
        $this->assertSame([$name, PluginReferenceType::Plan, $plan->public_id, 'Change the plan here if it should follow', ImportStepPlace::Here], [$line->name, $line->recordType, $line->record?->id->value, $line->step, $line->stepAt], 'Its line names the plan at the source and the plan made from it.');
        $this->assertSame([['field' => 'price', 'source' => $words(40000), 'here' => $words(36000)]], $line->differences);
    }

    public function test_a_plan_the_source_no_longer_gives_is_listed_once_and_the_plan_made_stays(): void
    {
        $source = $this->source(['readsPlans']);
        $name = 'Weekend '.$this->tail();
        $kept = self::level('lv5', 'Kept '.$this->tail(), 3000, ImportFields::TERM_MONTHLY);
        $this->held->hold($source->name(), self::level('lv4', $name, 2000, ImportFields::TERM_MONTHLY), $kept);
        $this->importFrom($source);
        $plan = $this->madeFor($source, 'lv4');
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $kept);

        $run = $this->importFrom($source);
        $again = $this->importFrom($source);

        $gone = 'The source no longer gives this plan; the plan made from it stays, not offered to the public.';
        $this->assertContains(['plans', 'lv4', $gone, null], $this->differencesOf($run));
        $this->assertSame(['Name another plan in the plan map for a record that still names it', null], $this->stepOf($run, 'plans', 'lv4'));
        $this->assertNotContains(['plans', 'lv4', $gone, null], $this->differencesOf($again), 'Its link ended, so it is listed once.');
        $this->assertSame([$name, false], [$this->stored(Plan::class)->whereKey($plan->id)->sole()->name, $this->stored(Plan::class)->whereKey($plan->id)->sole()->public_can_buy]);
    }

    public function test_a_run_that_made_a_plan_tells_each_holder_of_the_membership_role_once(): void
    {
        $holder = $this->membershipHolder();
        $source = $this->source(['readsPlans']);
        $this->held->hold($source->name(), self::level('lv4', 'Weekend '.$this->tail(), 2000, ImportFields::TERM_MONTHLY));

        $dry = $this->importFrom($source, dryRun: true);

        $this->assertSame([], $this->toldTo($holder), 'A dry run tells nobody.');
        $this->assertSame(1, $dry->madeCount, 'It counts what a real run would make.');

        $run = $this->importFrom($source);

        $told = $this->toldTo($holder);
        $this->assertCount(1, $told);
        $this->assertSame(ImportRecordsMadeNotices::RECORDS_MADE.'.'.$run->publicId->value, $told[0]['origin'], 'Sent under the run\'s id, so a run tried again tells nobody twice.');
        $values = $told[0]['target']->parameters;
        $this->assertSame([$source->name(), '1', '0'], [$values[ImportRecordsMadeNotices::SOURCE], $values[ImportRecordsMadeNotices::MADE_PLANS], $values[ImportRecordsMadeNotices::MADE_CERTIFICATIONS]]);
        $this->assertStringEndsWith('/admin/plugins/'.$source->id->value.'/runs/'.$run->publicId->value, $values[ImportRecordsMadeNotices::RUN_PAGE]);

        $this->importFrom($source);

        $this->assertCount(1, $this->toldTo($holder), 'A run that made nothing tells nobody.');
    }

    /**
     * A level as a source holds it, as a plan: in US dollars, renewed from the day joined, for one person,
     * with no approval, unless a field says otherwise.
     *
     * @param  string  $externalId  The source's id.
     * @param  string  $name  Its name.
     * @param  ?int  $price  Its price in minor units; null for none.
     * @param  string  $term  Its term, as the source gives it.
     * @param  array<string, string|int|float|bool|null>  $more  Other fields, by the import's names.
     */
    private static function level(string $externalId, string $name, ?int $price, string $term, array $more = []): ImportedRecord
    {
        return new ImportedRecord(ImportType::Plans, $externalId, [
            ImportFields::NAME => $name,
            ImportFields::PLAN_PRICE => $price,
            ImportFields::CURRENCY => 'USD',
            ImportFields::PLAN_TERM => $term,
            ImportFields::PLAN_TERM_ASSUMED => false,
            ImportFields::PLAN_RENEWS_FROM_JOIN => true,
            ImportFields::PEOPLE_COVERED => 1,
            ImportFields::NEEDS_APPROVAL => false,
            ...$more,
        ]);
    }

    /**
     * The plan a run made from a level, by the link it made.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id for the level.
     */
    private function madeFor(InstalledPlugin $source, string $externalId): Plan
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Plan->value)->where('source_reference', $externalId)->sole();

        return $this->stored(Plan::class)->whereKey($link->localId())->sole();
    }

    /**
     * The membership a source's record of a membership is linked to.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id for the record.
     */
    private function linkedMembership(InstalledPlugin $source, string $externalId): Membership
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Membership->value)->where('source_reference', $externalId)->sole();

        return $this->stored(Membership::class)->whereKey($link->localId())->sole();
    }

    /**
     * A person who holds the starting Membership role.
     */
    private function membershipHolder(): Person
    {
        $person = $this->people->person();
        $role = $this->stored(Role::class)->where('starting_key', StartingRoles::keyOf(StartingRoles::MEMBERSHIP))->whereNull('retired_at')->firstOrFail();
        $grant = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(RoleGrantService::class)->grantRole($person, $role, null, ActedBy::system())));
        $this->assertInstanceOf(RoleGrant::class, $grant);

        return $person;
    }

    /**
     * The notices of what a run made handed over for one person, in order.
     *
     * @param  Person  $person  The person.
     * @return list<array{key: string, target: NotificationTarget, origin: string}>
     */
    private function toldTo(Person $person): array
    {
        return array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === ImportRecordsMadeNotices::RECORDS_MADE && $sent['target']->recipient->person?->id === $person->id));
    }
}
