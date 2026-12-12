<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\LegacySubscriptions\LegacySubscriptionLinkedBy;
use App\Models\Imports\ImportLink;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\LegacySubscriptions\LegacySubscriptions;
use App\Support\Imports\ImportFields;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;
use Illuminate\Support\Facades\DB;

/**
 * A record of people that gives the payment company's id for a subscription the company runs itself has
 * it recorded for the person's membership in force, linked by the import, under the one payment plugin in
 * use that reports subscriptions (docs/design.md MIG-36, PAY-53, R498). Nothing is announced, and a run
 * brought again writes nothing (MIG-22). An id two records give, one recorded for another person, and a
 * source with no such plugin or two are listed, and nothing is recorded for them.
 */
final class ImportLegacySubscriptionsTest extends ImportsTestCase
{
    /** The plan the test's members hold, made with the first of them. */
    private ?Plan $plan = null;

    public function test_a_subscription_id_is_recorded_for_the_membership_in_force_and_a_second_run_writes_nothing(): void
    {
        $source = $this->source();
        $provider = $this->paymentPlugin();
        $reference = self::reference();
        $email = 'payer-'.$this->tail().'@example.org';
        $this->holdMember($source, 'a1', 'Aster Sample', [ImportFields::SUBSCRIPTION_REFERENCE => $reference, ImportFields::SUBSCRIPTION_PAYER_EMAIL => $email]);
        $outbox = $this->rows('hook_outbox');
        $jobs = $this->rows('jobs');

        $run = $this->importFrom($source);

        $this->assertNull($run->failure);
        $person = $this->person($source, 'a1');
        $recorded = $this->stored(LegacySubscription::class)->where('person_id', $person->id)->sole();
        $membership = $this->stored(Membership::class)->whereKey($this->link($source, ImportLinkType::Membership, 'a1:one')->localId())->sole();
        $this->assertSame(
            [$provider->recordId, $reference, $email, $membership->id, LegacySubscriptionLinkedBy::Import, null, null],
            [$recorded->plugin_id, $recorded->provider_reference, $recorded->payer_email, $recorded->membership_id, $recorded->linked_by, $recorded->amount, $recorded->interval_months],
        );
        $this->assertContains(['legacy subscriptions', 1, 1], $this->comparison($run));
        $this->assertSame([], $this->unplacedOf($run));
        $this->assertSame([$outbox, $jobs], [$this->rows('hook_outbox'), $this->rows('jobs')], 'Nothing is announced or queued for what an import brings.');
        $this->assertSame($recorded->id, $this->app->make(LegacySubscriptions::class)->holding($membership)?->id, 'The subscription holds the membership\'s renewal here.');
        $audited = DB::table('audit_entries')->where('record_public_id', $recorded->public_id)->count();

        $again = $this->importFrom($source);

        $this->assertSame([0, 0, 3], [$again->madeCount, $again->changedCount, $again->unchangedCount], 'The person, the membership and the subscription are each left unchanged.');
        $this->assertSame($audited, DB::table('audit_entries')->where('record_public_id', $recorded->public_id)->count(), 'Nothing of the subscription is written again.');
        $this->assertEquals($recorded->updated_at, $recorded->fresh()?->updated_at);
        $this->assertSame(1, $this->stored(LegacySubscription::class)->where('person_id', $person->id)->count());
        $this->assertContains(['legacy subscriptions', 1, 1], $this->comparison($again));
    }

    public function test_a_record_that_gives_no_id_records_nothing(): void
    {
        $source = $this->source();
        $this->paymentPlugin();
        $this->holdMember($source, 'b1', 'Basil Sample', [ImportFields::SUBSCRIPTION_REFERENCE => '', ImportFields::SUBSCRIPTION_PAYER_EMAIL => 'payer-'.$this->tail().'@example.org']);

        $run = $this->importFrom($source);

        $this->assertSame(0, $this->stored(LegacySubscription::class)->where('person_id', $this->person($source, 'b1')->id)->count());
        $this->assertSame([], array_values(array_filter($this->comparison($run), static fn (array $line): bool => $line[0] === 'legacy subscriptions')), 'A run that names none says nothing of them.');
    }

    public function test_an_id_two_records_give_is_recorded_for_neither_and_each_is_listed(): void
    {
        $source = $this->source();
        $this->paymentPlugin();
        $plan = $this->memberships->plan();
        $this->mapPlans($source, ['one' => $plan]);
        $reference = self::reference();
        $this->held->hold(
            $source->name(),
            self::personRecord('c1', 'Clover Sample', [ImportFields::SUBSCRIPTION_REFERENCE => $reference]),
            self::personRecord('c2', 'Cress Sample', [ImportFields::SUBSCRIPTION_REFERENCE => $reference]),
            self::membershipRecord('c1:one', 'c1', 'one', $this->day(-10), $this->day(20)),
            self::membershipRecord('c2:one', 'c2', 'one', $this->day(-10), $this->day(20)),
        );

        $run = $this->importFrom($source);

        $this->assertSame(0, $this->stored(LegacySubscription::class)->where('provider_reference', $reference)->count());
        $why = 'Its legacy subscription is not recorded: another record of the source gives the same subscription id, so it is recorded for neither.';
        $this->assertEquals([new UnplacedEntry('legacySubscriptions', 'c1', $why), new UnplacedEntry('legacySubscriptions', 'c2', $why)], $this->notPlacedOf($run));
        $this->assertContains(['legacy subscriptions', 2, 0], $this->comparison($run));
    }

    public function test_with_no_plugin_that_reports_subscriptions_or_with_two_the_subscription_is_listed_as_not_placed(): void
    {
        $source = $this->source();
        $this->holdMember($source, 'd1', 'Dill Sample', [ImportFields::SUBSCRIPTION_REFERENCE => self::reference()]);

        $none = $this->importFrom($source);

        $this->assertEquals([new UnplacedEntry('legacySubscriptions', 'd1', 'Its legacy subscription is not recorded: no payment plugin in use reports subscriptions.')], $this->notPlacedOf($none));
        $this->assertSame(1, $none->unplacedCount);
        $this->paymentPlugin(abilities: [PaymentAbility::ChargesPaymentMethods]);

        $notReporting = $this->importFrom($source);

        $this->assertCount(1, $this->notPlacedOf($notReporting), 'A payment plugin that does not report subscriptions is not chosen.');
        $this->paymentPlugin();
        $this->paymentPlugin();

        $two = $this->importFrom($source);

        $this->assertEquals([new UnplacedEntry('legacySubscriptions', 'd1', 'Its legacy subscription is not recorded: more than one payment plugin in use reports subscriptions, and none is chosen for it.')], $this->notPlacedOf($two));
        $this->assertSame(0, $this->stored(LegacySubscription::class)->where('person_id', $this->person($source, 'd1')->id)->count());
    }

    public function test_an_id_recorded_here_for_another_person_is_listed_and_left(): void
    {
        $source = $this->source();
        $provider = $this->paymentPlugin();
        $reference = self::reference();
        $other = $this->people->person();
        $theirs = $this->memberships->inGoodStanding($this->memberships->plan(), $other);
        $this->assertNotNull($provider->recordId);
        DB::transaction(fn (): LegacySubscription => $this->app->make(LegacySubscriptions::class)->recordFromImport($provider->recordId, $other, $theirs, $reference, null));
        $this->holdMember($source, 'e1', 'Elder Sample', [ImportFields::SUBSCRIPTION_REFERENCE => $reference]);

        $run = $this->importFrom($source);

        $this->assertSame($other->id, $this->stored(LegacySubscription::class)->where('provider_reference', $reference)->sole()->person_id);
        $this->assertEquals([new UnplacedEntry('legacySubscriptions', 'e1', 'Its legacy subscription is recorded here for another person, so it is not recorded for this one.')], $this->notPlacedOf($run));
    }

    public function test_a_person_with_no_membership_in_force_has_the_subscription_listed(): void
    {
        $source = $this->source();
        $this->paymentPlugin();
        $this->held->hold($source->name(), self::personRecord('f1', 'Fennel Sample', [ImportFields::SUBSCRIPTION_REFERENCE => self::reference()]));

        $run = $this->importFrom($source);

        $this->assertSame(0, $this->stored(LegacySubscription::class)->where('person_id', $this->person($source, 'f1')->id)->count());
        $this->assertEquals([new UnplacedEntry('legacySubscriptions', 'f1', 'Its legacy subscription is not recorded: the person holds no membership in force here.')], $this->notPlacedOf($run));
    }

    public function test_the_payer_email_follows_the_source_and_one_that_is_not_an_address_is_not_kept(): void
    {
        $source = $this->source();
        $this->paymentPlugin();
        $reference = self::reference();
        $this->holdMember($source, 'g1', 'Ginger Sample', [ImportFields::SUBSCRIPTION_REFERENCE => $reference, ImportFields::SUBSCRIPTION_PAYER_EMAIL => 'first-'.$this->tail().'@example.org']);
        $this->importFrom($source);
        $moved = 'second-'.$this->tail().'@example.org';
        $this->held->clear($source->name());
        $this->holdMember($source, 'g1', 'Ginger Sample', [ImportFields::SUBSCRIPTION_REFERENCE => $reference, ImportFields::SUBSCRIPTION_PAYER_EMAIL => $moved]);

        $changed = $this->importFrom($source);

        $this->assertSame($moved, $this->stored(LegacySubscription::class)->where('provider_reference', $reference)->sole()->payer_email);
        $this->assertSame(1, $changed->changedCount);
        $this->held->clear($source->name());
        $this->holdMember($source, 'g1', 'Ginger Sample', [ImportFields::SUBSCRIPTION_REFERENCE => $reference, ImportFields::SUBSCRIPTION_PAYER_EMAIL => 'not an address']);

        $wrong = $this->importFrom($source);

        $this->assertNull($this->stored(LegacySubscription::class)->where('provider_reference', $reference)->sole()->payer_email);
        $this->assertEquals([new UnplacedEntry('legacySubscriptions', 'g1', 'Its legacy subscription\'s payer email address is not an email address, so it is not kept.')], $this->unplacedOf($wrong));
        $this->assertSame([], $this->notPlacedOf($wrong));
    }

    public function test_one_linked_another_way_is_left_as_it_is(): void
    {
        $source = $this->source();
        $provider = $this->paymentPlugin();
        $reference = self::reference();
        $this->holdMember($source, 'h1', 'Hyssop Sample', [ImportFields::SUBSCRIPTION_REFERENCE => $reference, ImportFields::SUBSCRIPTION_PAYER_EMAIL => 'kept-'.$this->tail().'@example.org']);
        $this->importFrom($source);
        $recorded = $this->stored(LegacySubscription::class)->where('plugin_id', $provider->recordId)->where('provider_reference', $reference)->sole();
        $recorded->linked_by = LegacySubscriptionLinkedBy::Email;
        DB::transaction(static fn (): bool => $recorded->save());
        $this->held->clear($source->name());
        $this->holdMember($source, 'h1', 'Hyssop Sample', [ImportFields::SUBSCRIPTION_REFERENCE => $reference, ImportFields::SUBSCRIPTION_PAYER_EMAIL => 'other-'.$this->tail().'@example.org']);

        $run = $this->importFrom($source);

        $this->assertSame($recorded->payer_email, $recorded->fresh()?->payer_email, 'A subscription a match by email linked keeps what the match kept.');
        $this->assertSame(0, $run->changedCount);
        $this->assertContains(['legacy subscriptions', 1, 1], $this->comparison($run));
    }

    public function test_a_dry_run_records_nothing_and_says_what_a_real_run_would(): void
    {
        $source = $this->source();
        $this->paymentPlugin();
        $this->holdMember($source, 'k1', 'Kale Sample', [ImportFields::SUBSCRIPTION_REFERENCE => self::reference()]);
        $before = $this->rows('legacy_subscriptions');

        $run = $this->importFrom($source, dryRun: true);

        $this->assertSame($before, $this->rows('legacy_subscriptions'));
        $this->assertContains(['legacy subscriptions', 1, 1], $this->comparison($run));
    }

    /**
     * Hold a person with a membership in force for a source, the person's record carrying more fields.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id for the person.
     * @param  string  $name  Their name.
     * @param  array<string, string|int|float|bool|null>  $more  The person's other fields, by the import's names.
     */
    private function holdMember(InstalledPlugin $source, string $externalId, string $name, array $more): void
    {
        $this->plan ??= $this->memberships->plan();
        $this->mapPlans($source, ['one' => $this->plan]);
        $this->held->hold($source->name(), self::personRecord($externalId, $name, $more), self::membershipRecord($externalId.':one', $externalId, 'one', $this->day(-10), $this->day(20)));
    }

    /**
     * A person a source's record was placed on.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id for them.
     */
    private function person(InstalledPlugin $source, string $externalId): Person
    {
        return $this->stored(Person::class)->whereKey($this->link($source, ImportLinkType::Person, $externalId)->localId())->sole();
    }

    /**
     * The live link of a source's record.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  ImportLinkType  $type  Its type.
     * @param  string  $externalId  The source's id for it.
     */
    private function link(InstalledPlugin $source, ImportLinkType $type, string $externalId): ImportLink
    {
        return $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', $type->value)->where('source_reference', $externalId)->sole();
    }

    /**
     * An invented id of a subscription at a payment company, of the test's own.
     */
    private static function reference(): string
    {
        return 'I-'.strtoupper(bin2hex(random_bytes(6)));
    }
}
