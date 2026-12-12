<?php

declare(strict_types=1);

namespace Tests\Feature\LegacySubscriptions;

use App\Contracts\Capabilities\PaymentSubscriptionPayment;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PluginState;
use App\Enums\LegacySubscriptions\LegacyShadowRowType;
use App\Enums\LegacySubscriptions\LegacySubscriptionLinkedBy;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PlanTerm;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\LegacySubscriptions\LegacyShadowRows;
use App\Services\LegacySubscriptions\LegacySubscriptionComparison;
use App\Services\LegacySubscriptions\LegacySubscriptionsNotPaid;
use App\Services\Memberships\MembershipDays;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\IntegrationSettings;
use App\Support\LegacySubscriptions\LegacySubscriptionSettings;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\FakeActorContext;
use Tests\Support\IntegrationKeys\KeysAlone;
use Tests\Support\MemoryLogger;
use Tests\Support\Payments\GivenPaymentPluginUses;

/**
 * The legacy subscriptions on record set beside the payments their payment company took (docs/design.md
 * MIG-35, PAY-52, P6) through the real route, the clock stopped and the fake payment company answering:
 * records that match give equal lines and no difference, at a plugin with every column of the payment
 * settings at No as at any other, where one is made by hand too; each type of difference is found; a subscription
 * is live up to its interval and the late days and no day more, by its own interval, the record's, or a
 * year; the lines count by amount and by interval; thirteen periods of thirty days are asked, contiguous
 * and oldest first, each page by page and at most a hundred; a plugin refused, failing or slow is answered
 * with its refusal while another is answered as ever; of a subscription whose membership the import source
 * bills, the company's payments are set beside the payments the listener would have recorded, paired by the
 * payment's id or else by the day, on three lines; a plugin without the ability is not asked; a caller
 * is given only the differences about people whose name and money they see, and those about nobody here
 * only with the held payments' permission, the rest counted; a personal token and a key are answered as any
 * caller; and nothing is written, sent, or logged of a payer.
 */
final class LegacySubscriptionComparisonTest extends LegacySubscriptionsTestCase
{
    /** The operation's path. */
    private const string PATH = '/api/v1/legacySubscriptionComparison';

    /** What an admin who sees everything of it holds. */
    private const array ADMIN = [Permission::MoneyLegacySubscriptionView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MoneyAccountView, Permission::MoneyHeldPaymentView];

    private MemoryLogger $log;

    private MembershipDays $days;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->billingToday();
        $this->log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $this->log);
        $this->days = $this->app->make(MembershipDays::class);
    }

    public function test_records_that_match_give_equal_lines_and_no_difference_and_the_answer_is_not_stored(): void
    {
        ['person' => $person, 'email' => $email] = $this->member();
        $this->send($this->paymentReport('I-MATCH0000001', 'PAY-MATCH-1', 2500, $email, $this->now()->modify('-1 hour')));
        $this->paid('I-MATCH0000001', 31, 2500, $email);
        $this->paid('I-MATCH0000001', 0, 2500, $email, '-1 hour');
        [, $admin] = $this->signedIn(self::ADMIN);

        $response = $this->callOperation('GET', self::PATH, headers: $admin)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $item = $this->itemOf($response, $this->plugin);

        $this->assertNull($item['readRefused']);
        $this->assertSame([$this->moment($this->now()->modify('-390 days')), $this->moment($this->now())], [$item['readFrom'], $item['readUntil']]);
        $this->assertSame([
            ['subscriptions', null, null, 1, 1],
            ['noProviderId', null, null, 0, 0],
            ['byAmount', ['amount' => 2500, 'currency' => self::CURRENCY], null, 1, 1],
            ['byInterval', null, 1, 1, 1],
            ['paymentsWithoutShadowRow', null, null, 0, 0],
            ['shadowRowsWithoutPayment', null, null, 0, 0],
            ['shadowAmountsDiffer', null, null, 0, 0],
        ], self::lines($item));
        $this->assertSame([[], 0], [$item['differences'], $item['differencesNotShown']], 'A subscription that matches is no difference.');
        $this->assertSame($person->id, $this->subscription('I-MATCH0000001')->person_id, 'The record the report made is the one compared.');
    }

    public function test_a_subscription_at_a_plugin_with_every_column_at_no_is_made_read_and_compared_as_before(): void
    {
        GivenPaymentPluginUses::remove($this->settings, $this->plugin);
        ['person' => $person, 'email' => $email] = $this->member();
        ['person' => $otherPerson, 'membership' => $other] = $this->member();
        $this->send($this->paymentReport('I-NOUSE0000001', 'PAY-NOUSE-1', 2500, $email, $this->now()->modify('-1 hour')));
        $this->paid('I-NOUSE0000001', 31, 2500, $email);
        $this->paid('I-NOUSE0000001', 0, 2500, $email, '-1 hour');
        [, $admin] = $this->signedIn(self::ADMIN);
        [, $manager] = $this->signedIn([Permission::MoneyLegacySubscriptionCreate, Permission::MoneyLegacySubscriptionEdit, Permission::MoneyLegacySubscriptionEnd, Permission::MoneyLegacySubscriptionView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MoneyAccountView]);

        $item = $this->itemOf($this->callOperation('GET', self::PATH, headers: $admin)->assertStatus(200), $this->plugin);
        $made = $this->callOperationFromRead('POST', '/api/v1/legacySubscriptions', ['pluginId' => $this->plugin->id->value, 'membershipId' => $other->public_id, 'intervalMonths' => 1], [...$manager, 'Idempotency-Key' => 'make-'.$this->unknownId()->value]);

        $this->assertNull($item['readRefused']);
        $this->assertSame([
            ['subscriptions', null, null, 1, 1],
            ['noProviderId', null, null, 0, 0],
            ['byAmount', ['amount' => 2500, 'currency' => self::CURRENCY], null, 1, 1],
            ['byInterval', null, 1, 1, 1],
            ['paymentsWithoutShadowRow', null, null, 0, 0],
            ['shadowRowsWithoutPayment', null, null, 0, 0],
            ['shadowAmountsDiffer', null, null, 0, 0],
        ], self::lines($item));
        $this->assertSame([[], 0], [$item['differences'], $item['differencesNotShown']]);
        $this->assertSame($person->id, $this->subscription('I-NOUSE0000001')->person_id, 'The report read at the plugin made the record.');
        $made->assertStatus(201)->assertJsonPath('person.id', $otherPerson->public_id);
    }

    public function test_each_type_of_difference_is_found_and_the_lines_count_by_amount_and_by_interval(): void
    {
        $holders = [];
        foreach (['unseen', 'old', 'noId', 'amount', 'interval', 'ended'] as $name) {
            $holders[$name] = $this->holder();
        }
        $records = [
            'unseen' => $this->record($holders['unseen'], 'I-UNSEEN000001', 2500, 1),
            'old' => $this->record($holders['old'], 'I-OLD000000001', 2500, 1),
            'noId' => $this->record($holders['noId'], null, 2500, 1),
            'amount' => $this->record($holders['amount'], 'I-AMOUNT000001', 2500, 1),
            'interval' => $this->record($holders['interval'], 'I-INTERVAL0001', 2500, 12),
            'ended' => $this->record($holders['ended'], 'I-ENDED0000001', 2500, 1, $this->now()->modify('-20 days')),
        ];
        $this->paid('I-OLD000000001', 200, 2500, null);
        $this->paid('I-OLD000000001', 170, 2500, null);
        $this->paid('I-AMOUNT000001', 31, 3000, null);
        $this->paid('I-AMOUNT000001', 1, 3000, null);
        $this->paid('I-INTERVAL0001', 31, 2500, null);
        $this->paid('I-INTERVAL0001', 1, 2500, null);
        $this->paid('I-NOBODY000001', 1, 2500, 'unknown-payer@example.org');
        $this->paid('I-ENDED0000001', 31, 2500, null);
        $this->paid('I-ENDED0000001', 1, 2500, null);
        [, $admin] = $this->signedIn(self::ADMIN);

        $item = $this->itemOf($this->callOperation('GET', self::PATH, headers: $admin)->assertStatus(200), $this->plugin);

        $rows = $item['differences'];
        $this->assertSame(['notActiveAtProvider', 'notActiveAtProvider', 'noProviderId', 'amountDiffers', 'intervalDiffers', 'noRecordHere', 'liveAfterEnded'], array_column($rows, 'type'));
        $notLive = [$rows[0], $rows[1]];
        usort($notLive, static fn (array $one, array $other): int => [$one['person']['name'], $one['providerReference']] <=> [$other['person']['name'], $other['providerReference']]);
        $this->assertSame([$rows[0]['providerReference'], $rows[1]['providerReference']], array_column($notLive, 'providerReference'), 'Rows of one type are ordered by the person\'s name.');
        $byKey = array_column($rows, null, 'providerReference');
        $this->assertSame([0, null, null], [$byKey['I-UNSEEN000001']['paymentsAtProvider'], $byKey['I-UNSEEN000001']['amountAtProvider'], $byKey['I-UNSEEN000001']['lastPaidOnAtProvider']], 'One never seen at the company is not live there.');
        $this->assertSame([2, $this->dayAgo(170), 1], [$byKey['I-OLD000000001']['paymentsAtProvider'], $byKey['I-OLD000000001']['lastPaidOnAtProvider'], $byKey['I-OLD000000001']['intervalMonthsAtProvider']], 'One last paid too long ago is not live there.');
        $this->assertSame([$records['noId']->public_id, $holders['noId']['person']->public_id, null], [$rows[2]['legacySubscriptionId'], $rows[2]['person']['id'], $rows[2]['providerReference']]);
        $this->assertSame([['amount' => 2500, 'currency' => self::CURRENCY], ['amount' => 3000, 'currency' => self::CURRENCY], 1], [$byKey['I-AMOUNT000001']['amountHere'], $byKey['I-AMOUNT000001']['amountAtProvider'], $byKey['I-AMOUNT000001']['intervalMonthsAtProvider']]);
        $this->assertSame([12, 1], [$byKey['I-INTERVAL0001']['intervalMonthsHere'], $byKey['I-INTERVAL0001']['intervalMonthsAtProvider']]);
        $this->assertSame([null, null, 'unknown-payer@example.org', ['amount' => 2500, 'currency' => self::CURRENCY], null, $this->dayAgo(1), 1], [
            $byKey['I-NOBODY000001']['legacySubscriptionId'], $byKey['I-NOBODY000001']['person'], $byKey['I-NOBODY000001']['payerEmail'],
            $byKey['I-NOBODY000001']['amountAtProvider'], $byKey['I-NOBODY000001']['intervalMonthsAtProvider'], $byKey['I-NOBODY000001']['lastPaidOnAtProvider'], $byKey['I-NOBODY000001']['paymentsAtProvider'],
        ]);
        $this->assertSame([$records['ended']->public_id, $this->dayAgo(1)], [$byKey['I-ENDED0000001']['legacySubscriptionId'], $byKey['I-ENDED0000001']['lastPaidOnAtProvider']]);
        $this->assertSame([
            ['subscriptions', null, null, 4, 5],
            ['noProviderId', null, null, 0, 1],
            ['byAmount', ['amount' => 2500, 'currency' => self::CURRENCY], null, 3, 5],
            ['byAmount', ['amount' => 3000, 'currency' => self::CURRENCY], null, 1, 0],
            ['byInterval', null, 1, 3, 4],
            ['byInterval', null, 12, 0, 1],
            ['paymentsWithoutShadowRow', null, null, 0, 0],
            ['shadowRowsWithoutPayment', null, null, 0, 0],
            ['shadowAmountsDiffer', null, null, 0, 0],
        ], self::lines($item), 'Live there: the amount, the interval, the one nobody has and the ended one; active here: every record but the ended one.');
        $this->assertSame(0, $item['differencesNotShown']);
    }

    public function test_a_subscription_is_live_up_to_its_interval_and_the_late_days_and_no_day_more(): void
    {
        $late = $this->app->make(SettingsReader::class)->integer(LegacySubscriptionSettings::LATE_DAYS);
        $today = $this->days->today();
        $last = null;
        for ($back = 20; $back < 80 && $last === null; $back++) {
            $day = MembershipDetails::addDays($today, -$back);
            if (MembershipDetails::addDays(LegacySubscriptionsNotPaid::addMonths($day, 1), $late) === $today
                && MembershipDetails::addDays(LegacySubscriptionsNotPaid::addMonths(MembershipDetails::addDays($day, -1), 1), $late) !== $today) {
                $last = $day;
            }
        }
        $this->assertNotNull($last);
        $before = MembershipDetails::addDays($last, -1);
        foreach (['I-BOUNDARY0001' => $last, 'I-BOUNDARY0002' => $before] as $key => $day) {
            $this->provider->subscriptionPayments[] = $this->payment($key, MembershipDetails::addDays($day, -30), 2500);
            $this->provider->subscriptionPayments[] = $this->payment($key, $day, 2500);
        }
        [, $admin] = $this->signedIn(self::ADMIN);

        $item = $this->itemOf($this->callOperation('GET', self::PATH, headers: $admin)->assertStatus(200), $this->plugin);

        $this->assertSame([['noRecordHere', 'I-BOUNDARY0001', 1]], array_map(static fn (array $row): array => [$row['type'], $row['providerReference'], $row['intervalMonthsAtProvider']], $item['differences']),
            'Live on the last day of its interval and the late days, and not one day after.');
        $this->assertSame(['subscriptions', null, null, 1, 0], self::lines($item)[0]);
    }

    public function test_the_interval_is_worked_out_and_without_two_payments_is_the_record_s_or_else_a_year(): void
    {
        $holder = $this->holder();
        $this->record($holder, 'I-FALLBACK0001', 2500, 1);
        $this->paid('I-FALLBACK0001', 45, 2500, null);
        $this->paid('I-QUARTER00001', 93, 7500, null);
        $this->paid('I-QUARTER00001', 1, 7500, null);
        $this->paid('I-YEARLY000001', 300, 30000, null);
        [, $admin] = $this->signedIn(self::ADMIN);

        $item = $this->itemOf($this->callOperation('GET', self::PATH, headers: $admin)->assertStatus(200), $this->plugin);

        $this->assertSame([
            ['notActiveAtProvider', 'I-FALLBACK0001', null],
            ['noRecordHere', 'I-QUARTER00001', 3],
            ['noRecordHere', 'I-YEARLY000001', null],
        ], array_map(static fn (array $row): array => [$row['type'], $row['providerReference'], $row['intervalMonthsAtProvider']], $item['differences']),
            'Ninety-two days are three months; one payment has no interval, and is held to the record\'s month, or else to a year.');
    }

    public function test_a_subscription_paused_and_taken_up_again_keeps_its_interval(): void
    {
        $holder = $this->holder();
        $this->record($holder, 'I-PAUSED000001', 2500, 1);
        foreach ([300, 270, 240, 210, 180, 150, 1] as $daysAgo) {
            $this->paid('I-PAUSED000001', $daysAgo, 2500, null);
        }
        [, $admin] = $this->signedIn(self::ADMIN);

        $item = $this->itemOf($this->callOperation('GET', self::PATH, headers: $admin)->assertStatus(200), $this->plugin);

        $this->assertSame([], $item['differences'], 'Five months without a payment before the newest are not its interval.');
    }

    public function test_thirteen_periods_of_thirty_days_are_asked_oldest_first_and_each_page_by_its_cursor(): void
    {
        $this->provider->answersWrong['listSubscriptionPayments'] = 'onePerPage';
        foreach ([5, 4, 3] as $daysAgo) {
            $this->paid('I-PAGED0000001', $daysAgo * 30 + 2, 2500, null);
        }
        $this->paid('I-PAGED0000001', 1, 2500, null);
        $this->paid('I-PAGED0000001', 1, 2500, null, '-1 hour');
        [, $admin] = $this->signedIn(self::ADMIN);

        $item = $this->itemOf($this->callOperation('GET', self::PATH, headers: $admin)->assertStatus(200), $this->plugin);

        $periods = [];
        foreach ($this->provider->subscriptionPaymentsAsked as $asked) {
            $periods[$asked->from->getTimestamp().'-'.$asked->until->getTimestamp()] = [$asked->from, $asked->until];
        }
        $periods = array_values($periods);
        $this->assertCount(LegacySubscriptionComparison::PERIODS, $periods);
        $this->assertSame($this->now()->modify('-390 days')->getTimestamp(), $periods[0][0]->getTimestamp(), 'The oldest first.');
        $this->assertSame($this->now()->getTimestamp(), $periods[12][1]->getTimestamp(), 'Up to now.');
        foreach ($periods as $index => [$from, $until]) {
            $this->assertSame(30 * 86_400, $until->getTimestamp() - $from->getTimestamp(), 'Each of thirty days.');
            if ($index > 0) {
                $this->assertSame($periods[$index - 1][1]->getTimestamp(), $from->getTimestamp(), 'Each starts where the one before ends.');
            }
        }
        $this->assertSame(5, $item['differences'][0]['paymentsAtProvider'] ?? null, 'Every page of each period is read.');
        $this->assertSame([null, 14], [$item['readRefused'], count($this->provider->subscriptionPaymentsAsked)], 'A page for each period, and two for the last, which holds two payments.');
    }

    public function test_a_period_past_a_hundred_pages_refuses_the_plugin_s_item(): void
    {
        $this->provider->answersWrong['listSubscriptionPayments'] = 'neverEnds';
        $this->record($this->holder(), 'I-PAGES0000001', 2500, 1);
        [, $admin] = $this->signedIn(self::ADMIN);

        $item = $this->itemOf($this->callOperation('GET', self::PATH, headers: $admin)->assertStatus(200), $this->plugin);

        $this->assertSame(['code' => 'unavailable', 'message' => 'The payment company answered more than one comparison reads. Compare by hand.'], $item['readRefused']);
        $this->assertSame([[], [], 0], [$item['lines'], $item['differences'], $item['differencesNotShown']]);
        $this->assertCount(LegacySubscriptionComparison::MOST_PAGES, $this->provider->subscriptionPaymentsAsked, 'The first period is read to its limit, and nothing after.');
    }

    public function test_a_reading_past_the_limit_on_one_call_to_a_plugin_refuses_the_plugin_s_item(): void
    {
        $limit = $this->app->make(SettingsReader::class)->integer(IntegrationSettings::CALL_SECONDS);
        $this->provider->answersWrong['listSubscriptionPayments'] = 'neverEnds';
        $this->provider->whileAsked['listSubscriptionPayments'] = static function () use ($limit): void {
            Carbon::setTestNow(Carbon::now()->addSeconds(intdiv($limit, 3)));
        };
        [, $admin] = $this->signedIn(self::ADMIN);

        $response = $this->callOperation('GET', self::PATH, headers: $admin)->assertStatus(200);

        $this->assertSame(['code' => 'unavailable', 'message' => 'The payment company took too long to answer. Try again later.'], $this->itemOf($response, $this->plugin)['readRefused']);
        $this->assertLessThan(LegacySubscriptionComparison::MOST_PAGES, count($this->provider->subscriptionPaymentsAsked), 'It stops at the limit, long before the page cap.');
    }

    public function test_the_payments_the_listener_would_have_recorded_are_set_beside_the_companys_on_three_lines(): void
    {
        ['membership' => $membership, 'email' => $email] = $this->member();
        $this->app->make(MembershipRepository::class)->changeBiller($membership, MembershipBiller::ImportSource);
        $key = 'I-SHADOW000001';
        $this->send($this->paymentReport($key, 'PAY-SHADOW-1', 2500, $email, $this->now()->modify('-1 hour')));
        $subscription = $this->subscription($key);
        $rows = $this->app->make(LegacyShadowRows::class);
        $rows->write($subscription, LegacyShadowRowType::PaymentRecorded, $this->dayAgo(0), new Money(3000, self::CURRENCY), null);
        $rows->write($subscription, LegacyShadowRowType::PaymentRecorded, $this->dayAgo(1), new Money(2500, self::CURRENCY), null);
        $this->provider->subscriptionPayments[] = new PaymentSubscriptionPayment($key, 'PAY-SHADOW-1', new Money(2500, self::CURRENCY), $this->now()->modify('-1 hour'), $email);
        $this->paid($key, 0, 2500, $email, '-30 minutes');
        $this->paid($key, 0, 2500, $email, '-20 minutes');
        [, $admin] = $this->signedIn(self::ADMIN);

        $item = $this->itemOf($this->callOperation('GET', self::PATH, headers: $admin)->assertStatus(200), $this->plugin);

        $lines = self::lines($item);
        $this->assertContains(['paymentsWithoutShadowRow', null, null, 1, 0], $lines, 'A payment no row answers.');
        $this->assertContains(['shadowRowsWithoutPayment', null, null, 0, 1], $lines, 'A row no payment answers.');
        $this->assertContains(['shadowAmountsDiffer', null, null, 1, 1], $lines, 'A row paired by its day, of another amount; the row of the report is paired by the payment\'s id.');
        $shadow = array_values(array_filter($item['differences'], static fn (array $row): bool => in_array($row['type'], ['noShadowRow', 'shadowRowWithoutPayment', 'shadowAmountDiffers'], true)));
        $this->assertEqualsCanonicalizing([
            ['noShadowRow', null, ['amount' => 2500, 'currency' => self::CURRENCY]],
            ['shadowRowWithoutPayment', ['amount' => 2500, 'currency' => self::CURRENCY], null],
            ['shadowAmountDiffers', ['amount' => 3000, 'currency' => self::CURRENCY], ['amount' => 2500, 'currency' => self::CURRENCY]],
        ], array_map(static fn (array $row): array => [$row['type'], $row['amountHere'], $row['amountAtProvider']], $shadow));
    }

    public function test_a_plugin_refused_failing_or_slow_is_answered_with_its_refusal_and_another_as_ever(): void
    {
        $other = $this->fakePlugin();
        $this->paid('I-SHARED000001', 1, 2500, null);
        [, $admin] = $this->signedIn(self::ADMIN);

        foreach (['refuse' => 'invalidArgument', 'throw' => 'unavailable', 'slow' => 'unavailable'] as $how => $code) {
            $this->script->misbehave($this->plugin->name(), 'listSubscriptionPayments', $how);
            $response = $this->callOperation('GET', self::PATH, headers: $admin)->assertStatus(200);

            $refused = $this->itemOf($response, $this->plugin);
            $this->assertSame($code, $refused['readRefused']['code'] ?? null, "A plugin that does {$how} is refused.");
            $this->assertIsString($refused['readRefused']['message']);
            $this->assertStringNotContainsString('must not reach', $refused['readRefused']['message'], 'A fault\'s own words are held.');
            $this->assertSame([[], []], [$refused['lines'], $refused['differences']]);
            $answered = $this->itemOf($response, $other);
            $this->assertNull($answered['readRefused'], "Beside a plugin that does {$how}, the other is answered.");
            $this->assertSame(['noRecordHere'], array_column($answered['differences'], 'type'));
        }
        $this->assertSame('The company will not list its subscriptions\' payments now.', $this->itemOf($this->callOperationAfterRefusal($admin), $this->plugin)['readRefused']['message'], 'A plugin\'s own refusal keeps its words.');
    }

    public function test_a_plugin_without_the_ability_is_not_asked_and_none_gives_an_empty_list(): void
    {
        $without = $this->fakePlugin(['abilities' => array_values(array_diff(array_map(static fn (PaymentAbility $ability): string => $ability->value, PaymentAbility::cases()), [PaymentAbility::ReadsSubscriptionPayments->value]))]);
        [, $admin] = $this->signedIn(self::ADMIN);

        $items = $this->callOperation('GET', self::PATH, headers: $admin)->assertStatus(200)->json('items');
        $this->assertIsArray($items);
        $this->assertNotContains($without->id->value, array_column($items, 'pluginId'));
        $this->assertContains($this->plugin->id->value, array_column($items, 'pluginId'));

        $this->enable($this->plugin->name(), PluginState::Off);
        $this->provider->subscriptionPaymentsAsked = [];
        $this->callOperation('GET', self::PATH, headers: $admin)->assertStatus(200)->assertExactJson(['items' => []]);
        $this->assertSame([], $this->provider->subscriptionPaymentsAsked, 'No plugin is asked.');
    }

    public function test_a_caller_is_given_only_the_differences_they_may_see_and_the_rest_are_counted(): void
    {
        $holder = $this->holder();
        $this->record($holder, 'I-SEEN00000001', 2500, 1);
        $this->paid('I-NOBODY000002', 1, 2500, 'unknown-payer@example.org');
        [, $admin] = $this->signedIn(self::ADMIN);
        [, $blind] = $this->signedIn([Permission::MoneyLegacySubscriptionView]);
        [, $member] = $this->signedIn(person: $holder['person']);
        [, $token] = $this->signedInWithPersonalToken(self::ADMIN, $this->withFactor());
        $key = KeysAlone::make($this->app, $this->people, self::ADMIN);
        // A key holds the subscriptions' permission without the held payments'.
        $noHeld = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::MoneyLegacySubscriptionView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MoneyAccountView]));

        $this->callOperation('GET', self::PATH, headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', self::PATH.'?pluginId='.$this->plugin->id->value, headers: $admin)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $seen = [];
        foreach (['admin' => $admin, 'noHeld' => $noHeld, 'blind' => $blind, 'token' => $token, 'key' => KeysAlone::headers($key)] as $who => $headers) {
            $response = $this->callOperation('GET', self::PATH, headers: $headers);
            $this->assertSame(200, $response->getStatusCode(), "{$who}: ".$response->getContent());
            $item = $this->itemOf($response, $this->plugin);
            $seen[$who] = [array_column($item['differences'], 'type'), $item['differencesNotShown'], self::lines($item)[0]];
        }

        $lines = ['subscriptions', null, null, 1, 1];
        $this->assertSame([
            'admin' => [['notActiveAtProvider', 'noRecordHere'], 0, $lines],
            'noHeld' => [['notActiveAtProvider'], 1, $lines],
            'blind' => [[], 2, $lines],
            'token' => [['notActiveAtProvider', 'noRecordHere'], 0, $lines],
            'key' => [['notActiveAtProvider', 'noRecordHere'], 0, $lines],
        ], $seen, 'A personal token and a key are answered as any caller; the lines are given whole.');
    }

    public function test_nothing_is_written_or_sent_and_nothing_of_a_payer_is_logged(): void
    {
        ['membership' => $membership, 'email' => $email] = $this->member();
        $this->send($this->paymentReport('I-QUIET0000001', 'PAY-QUIET-1', 2500, $email, $this->now()->modify('-1 hour')));
        $this->record($this->holder(), 'I-QUIETOLD0001', 2500, 1);
        $this->paid('I-QUIET0000001', 0, 3000, 'quiet-payer@example.org', '-1 hour');
        $this->paid('I-QUIETNOBODY1', 2, 2500, 'quiet-nobody@example.org');
        $this->workCalls();
        $tables = ['payments', 'invoices', 'invoice_lines', 'legacy_subscriptions', 'legacy_subscription_reports', 'held_payments', 'recovery_cases', 'messages', 'audit_entries', 'jobs', 'memberships'];
        [, $admin] = $this->signedIn(self::ADMIN);
        $before = $this->counts($tables);
        $paidThrough = $this->paidThrough($membership);
        $changed = DB::table('legacy_subscriptions')->max('updated_at');
        $logFrom = count($this->log->entries());

        $item = $this->itemOf($this->callOperation('GET', self::PATH, headers: $admin)->assertStatus(200), $this->plugin);

        $this->assertSame(['notActiveAtProvider', 'amountDiffers', 'noRecordHere'], array_column($item['differences'], 'type'));
        $this->assertSame($before, $this->counts($tables), 'Nothing is written: no payment, invoice, subscription, report, held payment, case, message, audit entry or job.');
        $this->assertSame([$paidThrough, $changed], [$this->paidThrough($membership), DB::table('legacy_subscriptions')->max('updated_at')], 'No standing changes.');
        $logged = (string) json_encode(array_slice($this->log->entries(), $logFrom));
        foreach (['I-QUIET0000001', 'I-QUIETOLD0001', 'I-QUIETNOBODY1', 'quiet-payer@example.org', 'quiet-nobody@example.org', $email] as $secret) {
            $this->assertStringNotContainsString($secret, $logged, 'No subscription id or address is logged.');
        }
    }

    /**
     * The answer to a call made after the plugin was told to refuse, as a caller makes it.
     *
     * @param  array<string, string>  $headers  The caller.
     * @return TestResponse<Response>
     */
    private function callOperationAfterRefusal(array $headers): TestResponse
    {
        $this->script->misbehave($this->plugin->name(), 'listSubscriptionPayments', 'refuse');

        return $this->callOperation('GET', self::PATH, headers: $headers)->assertStatus(200);
    }

    /**
     * A person with a sign-in and an authenticator app set up, whose role's powers a personal token uses.
     */
    private function withFactor(): Person
    {
        $person = $this->people->withSignIn();
        $factors = $this->app->make(SecondFactorService::class);
        $secret = $factors->newAuthenticator($person)->secret;
        $this->assertNotInstanceOf(Refusal::class, $factors->setUpAuthenticator($person, 'Phone', $secret, $this->app->make(Google2FA::class)->getCurrentOtp($secret)));

        return $person;
    }

    /**
     * A person who holds a membership paid here up to yesterday, on the clock as it stands.
     *
     * @return array{person: Person, membership: Membership}
     */
    private function holder(): array
    {
        $today = $this->days->today();
        $person = $this->payer(null);
        $membership = $this->paidMembership($person, $this->planOf(PlanTerm::Monthly, 2500), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));

        return ['person' => $person, 'membership' => $membership];
    }

    /**
     * A subscription on record of the test's plugin, as an import or an admin makes one.
     *
     * @param  array{person: Person, membership: Membership}  $holder  Whom it pays for.
     * @param  ?string  $key  The payment company's id for it; null for none.
     * @param  int  $amount  Its amount, in cents.
     * @param  int  $months  Its interval.
     * @param  ?\DateTimeImmutable  $endedAt  When it ended; null while it is active.
     */
    private function record(array $holder, ?string $key, int $amount, int $months, ?\DateTimeImmutable $endedAt = null): LegacySubscription
    {
        return $this->actors->actingAs(FakeActorContext::person(), fn (): LegacySubscription => DB::transaction(function () use ($holder, $key, $amount, $months, $endedAt): LegacySubscription {
            $made = new LegacySubscription([
                'plugin_id' => $this->plugin->recordId,
                'provider_reference' => $key,
                'payer_email' => null,
                'person_id' => $holder['person']->id,
                'membership_id' => $holder['membership']->id,
                'amount' => $amount,
                'currency' => self::CURRENCY,
                'interval_months' => $months,
                'linked_by' => LegacySubscriptionLinkedBy::Admin,
                'ended_at' => $endedAt,
            ]);
            $made->save();

            return $made;
        }));
    }

    /**
     * A payment the company took for a subscription some days ago, at the hour the tests bill at.
     *
     * @param  string  $key  The subscription's id at the company.
     * @param  int  $daysAgo  How many days ago.
     * @param  int  $amount  What it took, in cents.
     * @param  ?string  $payer  The payer's address.
     * @param  string  $shift  How far from the hour, such as `-1 hour`.
     */
    private function paid(string $key, int $daysAgo, int $amount, ?string $payer, string $shift = '+0 seconds'): void
    {
        $at = $this->now()->modify("-{$daysAgo} days")->modify($shift);
        $this->provider->subscriptionPayments[] = new PaymentSubscriptionPayment($key, 'PAY-'.$key.'-'.$at->getTimestamp(), new Money($amount, self::CURRENCY), $at, $payer);
    }

    /**
     * A payment the company took for a subscription on a day of the organization's.
     *
     * @param  string  $key  The subscription's id at the company.
     * @param  string  $day  The day, `Y-m-d`.
     * @param  int  $amount  What it took, in cents.
     */
    private function payment(string $key, string $day, int $amount): PaymentSubscriptionPayment
    {
        return new PaymentSubscriptionPayment($key, 'PAY-'.$key.'-'.$day, new Money($amount, self::CURRENCY), $this->days->startOf($day)->modify('+12 hours'));
    }

    /**
     * The item of a plugin in an answer, failing where there is none.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return array<string, mixed>
     */
    private function itemOf(TestResponse $response, InstalledPlugin $plugin): array
    {
        $items = $response->json('items');
        $this->assertIsArray($items);
        foreach ($items as $item) {
            if (is_array($item) && ($item['pluginId'] ?? null) === $plugin->id->value) {
                return $item;
            }
        }
        $this->fail('The answer has an item for the plugin.');
    }

    /**
     * An item's lines, each as its measure, amount, interval and its two counts.
     *
     * @param  array<string, mixed>  $item  The item.
     * @return list<array{0: mixed, 1: mixed, 2: mixed, 3: mixed, 4: mixed}>
     */
    private static function lines(array $item): array
    {
        $lines = is_array($item['lines'] ?? null) ? $item['lines'] : [];

        return array_values(array_map(static fn (mixed $line): array => is_array($line) ? [$line['measure'], $line['amount'], $line['intervalMonths'], $line['atProvider'], $line['here']] : [null, null, null, null, null], $lines));
    }

    /**
     * How many rows each table holds.
     *
     * @param  list<string>  $tables  The tables.
     * @return array<string, int>
     */
    private function counts(array $tables): array
    {
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }

    /**
     * The moment now, on the stopped clock.
     */
    private function now(): \DateTimeImmutable
    {
        return $this->app->make(ClockInterface::class)->now();
    }

    /**
     * The organization's day some days ago, at the hour the tests bill at.
     *
     * @param  int  $days  How many days ago.
     */
    private function dayAgo(int $days): string
    {
        return $this->days->dayOf($this->now()->modify("-{$days} days"));
    }

    /**
     * A moment as an answer writes it.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private function moment(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
