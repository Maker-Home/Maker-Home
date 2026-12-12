<?php

declare(strict_types=1);

namespace Tests\Feature\Samples;

use App\Enums\Catalogue\TaskListKey;
use App\Enums\Integrations\PluginState;
use App\Enums\People\ContactPointType;
use App\Enums\Tasks\TaskRecordType;
use App\Services\Integrations\PluginRegistry;
use App\Support\Tasks\TaskDetails;
use Carbon\CarbonImmutable;
use Database\Fixtures\Samples\SamplePerson;
use Database\Fixtures\Samples\SampleRoster;
use Database\Fixtures\Samples\SampleSetWords;
use Illuminate\Support\Facades\DB;
use Tests\Support\Samples\OnlyTheSamplePaymentPlugin;

/**
 * The sample set's saved cards and payouts (docs/design.md PAY-9, PAY-14, PAY-51, OPS-6): on a machine whose
 * registry lists the development payment plugin, as a developer's machine's does, a load switches it on where
 * no other payment plugin has a yes in a column of the payment settings, and gives the sample member and each
 * sample member who pays by the month a saved card at it alone; a second load saves no card and makes no
 * registration. Three of those members' card payments are disputed, one of them for a seat in a class, and a
 * payment the plugin took for a subscription that matched nobody is held; a second load charges and disputes
 * nothing more. A load pays out the payments taken through the plugin a week at a time on the Wednesday
 * after, each less 2.9% and 30 cents, naming each payment's charge; none is paid out after now, and a second
 * load adds no payout. The tests read the development plugins' folder as a developer's machine does.
 *
 * The set is loaded with the development payment plugin, which the plain set's tests do not load it with, so
 * these tests are a class of their own; those of it that take seconds are {@see SampleCheckoutTest}.
 */
final class SampleCardsTest extends SampleSetTestCase
{
    use OnlyTheSamplePaymentPlugin;

    /**
     * Read the development plugins' folder and offer the development payment plugin alone, as a
     * developer's machine does.
     */
    #[\Override]
    protected function beforeLoad(): void
    {
        $this->withTheDevelopmentPlugins();
    }

    public function test_three_card_payments_are_disputed_and_a_payment_that_matched_nobody_is_held(): void
    {
        // Other tests of the run open disputes and hold payments of their own: only the set's are counted.
        $samples = $this->samplePeople();
        $disputes = array_filter($this->items(TaskListKey::Disputes), static fn (TaskDetails $detail): bool => $detail->person !== null && in_array($detail->person->id, $samples, true));
        $people = array_values(array_unique(array_map(static fn (TaskDetails $detail): ?string => $detail->person?->public_id, $disputes)));
        sort($people);
        $expected = [$this->person('Dev')->public_id, $this->person('Eli')->public_id, $this->person($this->firstName(4))->public_id];
        sort($expected);

        $this->assertSame($expected, $people, 'Each of the three members has a dispute open.');
        $this->assertSame(1, DB::table('disputes')->join('charges', 'charges.id', '=', 'disputes.charge_id')->join('charge_lines', 'charge_lines.charge_id', '=', 'charges.id')->join('invoice_lines', 'invoice_lines.id', '=', 'charge_lines.invoice_line_id')->whereIn('disputes.person_id', $samples)->where('invoice_lines.type', 'classSeat')->count(), 'One dispute is of a seat in a class.');
        $sampleHeld = DB::table('held_payments')->where('payment_reference', 'sample-subpay-unmatched')->value('public_id');
        $held = array_filter($this->items(TaskListKey::PaymentsWithNoMember), static fn (TaskDetails $detail): bool => $detail->type === TaskRecordType::HeldPayment && $detail->recordId->value === $sampleHeld);
        $this->assertCount(1, $held, 'The payment that matched nobody is held.');
    }

    public function test_every_sample_card_is_saved_at_the_development_payment_plugin_alone(): void
    {
        $plugin = DB::table('plugins')->where('name', 'SamplePayments')->first(['id', 'state']);
        $this->assertNotNull($plugin, 'The development payment plugin is on record.');
        $at = DB::table('payment_methods')->whereIn('person_id', $this->samplePeople())->whereNull('ended_at')->distinct()->pluck('plugin_id')->all();

        $this->assertSame([(int) $plugin->id], array_map(static fn (mixed $key): int => (int) $key, $at), 'The set\'s cards are at the development payment plugin and nowhere else.');
        $this->assertSame(PluginState::InUse->value, $plugin->state);
    }

    public function test_a_second_load_saves_no_card_and_makes_no_registration(): void
    {
        $disputes = DB::table('disputes')->count();
        $charges = DB::table('charges')->count();
        $cards = DB::table('payment_methods')->count();
        $registrations = DB::table('event_registrations')->count();
        $this->assertGreaterThan(0, $cards);

        [$exit, $output] = $this->runCommand('mh:db:load-samples');

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('development payment plugin', $output);
        $this->assertSame($cards, DB::table('payment_methods')->count());
        $this->assertSame($registrations, DB::table('event_registrations')->count());
        $this->assertSame($charges, DB::table('charges')->count(), 'No member is charged again.');
        $this->assertSame($disputes, DB::table('disputes')->count(), 'No payment is disputed again.');
    }

    public function test_a_load_pays_out_each_week_of_plugin_payments_on_the_wednesday_after_less_the_fees_and_a_second_load_adds_none(): void
    {
        $pluginKey = $this->samplePluginKey();
        $payouts = DB::table('payouts')->where('plugin_id', $pluginKey)->where('provider_reference', 'like', 'sample-payout-%')->orderByDesc('paid_out_at')->get();
        $this->assertNotEmpty($payouts, 'Eight weeks of payments are paid out.');
        $now = CarbonImmutable::now();
        foreach ($payouts as $payout) {
            $paidOutAt = CarbonImmutable::parse((string) $payout->paid_out_at)->utc();
            $this->assertTrue($paidOutAt->lessThanOrEqualTo($now), 'Nothing is paid out after now.');
            $this->assertSame(CarbonImmutable::WEDNESDAY, $paidOutAt->dayOfWeek);
        }
        $latest = $payouts->first();
        $this->assertNotNull($latest);
        $charges = DB::table('payout_items')->where('payout_id', $latest->id)->orderBy('position')->pluck('provider_reference')->all();
        $this->assertNotEmpty($charges);
        $paymentIds = array_map(static fn (string $charge): string => substr($charge, strlen('sample-charge-')), $charges);
        $amounts = DB::table('payments')->whereIn('public_id', $paymentIds)->pluck('amount')->all();
        $this->assertCount(count($charges), $amounts, 'Each charge is a payment the set took.');
        $fees = array_sum(array_map(static fn (int $amount): int => intdiv($amount * 290 + 5_000, 10_000) + 30, $amounts));
        $this->assertSame([array_sum($amounts), $fees, array_sum($amounts) - $fees], [(int) $latest->gross, (int) $latest->fees, (int) $latest->net]);

        [$exit, $output] = $this->runCommand('mh:db:load-samples');

        $this->assertSame(0, $exit, $output);
        $this->assertSame(count($payouts), DB::table('payouts')->where('plugin_id', $pluginKey)->where('provider_reference', 'like', 'sample-payout-%')->count(), 'A second load adds no payout.');
    }

    /**
     * The row keys of the set's people, by the address each is given.
     *
     * @return list<int>
     */
    private function samplePeople(): array
    {
        $emails = array_map(static fn (SamplePerson $sample): string => strtolower($sample->firstName).'.'.strtolower(SampleSetWords::FAMILY_NAME).'@'.SampleSetWords::EMAIL_DOMAIN, SampleRoster::people());

        return array_values(array_map(static fn (mixed $key): int => (int) $key, DB::table('contact_points')->where('type', ContactPointType::Email->value)->whereIn('value', $emails)->pluck('person_id')->all()));
    }

    /**
     * The development payment plugin's row key.
     */
    private function samplePluginKey(): int
    {
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->manifest->name === 'SamplePayments' && $plugin->recordId !== null) {
                return $plugin->recordId;
            }
        }
        $this->fail('The development payment plugin has no record.');
    }
}
