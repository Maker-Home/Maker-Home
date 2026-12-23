<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Billing\BillingRunOutcome;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PluginState;
use App\Enums\Integrations\SubscriptionReportType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\People\SavedMethodFilter;
use App\Http\Requests\Billing\ListUpcomingRenewalsRequest;
use App\Jobs\Billing\SendBillingNotice;
use App\Models\Integrations\PluginRecord;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Billing\BillingNotices;
use App\Services\Billing\ComingCharges;
use App\Services\Billing\RenewalsByInvoice;
use App\Services\People\PersonListing;
use App\Services\People\SignInAddressService;
use App\Support\Api\PageRequest;
use App\Support\Billing\BillingSettings;
use App\Support\Billing\NoSavedMethodReason;
use App\Support\Memberships\Money;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\People\PersonFilter;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;
use Tests\Support\Database\CountsStatements;
use Tests\Support\FakeActorContext;
use Tests\Support\Lists\OrganizationDays;
use Tests\Support\Payments\GivenPaymentPluginUses;

/**
 * Billing's reads, the renewals expected and the account, and the notice of a missing method (PAY-20, PAY-32, PAY-33,
 * PAY-49, MIG-27, SEC-10, QUE-3).
 *
 * The tests marked slow are out of the default run: `mh test phpunit integration --group slow`.
 */
final class BillingReadsTest extends BillingTestCase
{
    use CountsStatements;

    #[Group('slow')]
    public function test_a_held_renewal_is_listed_on_its_day_with_its_reasons_outside_the_total_and_its_run_writes_the_same_row(): void
    {
        $today = $this->billingToday();
        [$payer, $held, $heldOn] = $this->heldByLegacySubscription($this->payer(), $today);
        $other = $this->payer();
        $due = MembershipTermDays::after($today, 3);
        $byInvoice = $this->paidMembership($other, $this->planOf(), MembershipTermDays::monthBefore($due), MembershipTermDays::after($today, 2));
        $this->app->make(RenewalsByInvoice::class)->change($byInvoice, true);
        [, $as] = $this->signedIn([Permission::MoneyBillingRunView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MoneyAccountView]);

        $items = $this->callOperation('GET', '/api/v1/upcomingRenewals?from='.$today.'&until='.MembershipTermDays::after($today, 45), headers: $as)->assertStatus(200)->json('items');
        $this->assertIsArray($items);
        $mine = $this->renewalsOf($items, $held->public_id);
        $this->assertCount(1, $mine, 'A held renewal is listed on its day.');
        $this->assertSame(
            [$heldOn, ['id' => $payer->public_id, 'name' => $payer->display_name], 0, ['legacySubscription'], 2500],
            ApiTestCase::withoutTags([$mine[0]['dueOn'], $mine[0]['payer'], $mine[0]['listTotal']['amount'], $mine[0]['things'][0]['renewalHoldReasons'], $mine[0]['things'][0]['listPrice']['amount']]),
        );
        $invoiced = $this->renewalsOf($items, $byInvoice->public_id);
        $this->assertCount(1, $invoiced);
        $this->assertSame([$due, true, [], 2500], [$invoiced[0]['dueOn'], $invoiced[0]['things'][0]['renewsByInvoice'], $invoiced[0]['things'][0]['renewalHoldReasons'], $invoiced[0]['listTotal']['amount']]);

        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/account', headers: $as)->assertStatus(200)
            ->assertJsonPath('things.0.forId', $held->public_id)->assertJsonPath('things.0.renewalHoldReasons', ['legacySubscription']);
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/account', headers: $as)->assertStatus(200)
            ->assertJsonPath('things.0.renewsByInvoice', true)->assertJsonPath('things.0.renewalHoldReasons', []);

        $this->onDay($heldOn);
        $this->runHour();
        $this->assertCount(1, $this->renewals($payer), 'The held term is not invoiced.');
        $row = DB::table('billing_run_rows')->where('payer_person_id', $payer->id)->where('on_day', $heldOn)->first(['outcome', 'words']);
        $this->assertSame([BillingRunOutcome::LeftOut->value, 'Renewal is held: a subscription at the payment company still pays for it.'], [$row?->outcome, $row?->words]);
        [, $as] = $this->signedIn([Permission::MoneyBillingRunView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $rows = $this->callOperation('GET', '/api/v1/billingRuns?from='.$heldOn.'&until='.$heldOn, headers: $as)->assertStatus(200)->json('items');
        $this->assertIsArray($rows);
        $named = array_values(array_filter($rows, static fn (array $one): bool => ($one['payer']['id'] ?? null) === $payer->public_id));
        $this->assertSame([['id' => $payer->public_id, 'name' => $payer->display_name], 'leftOut', null], ApiTestCase::withoutTags([$named[0]['payer'], $named[0]['outcome'], $named[0]['invoiceId']]));
        $this->assertArrayNotHasKey('payerPersonId', $named[0]);
    }

    #[Group('slow')]
    public function test_a_day_of_four_payers_run_costs_the_statements_of_a_day_of_one(): void
    {
        $today = $this->billingToday();
        $plan = $this->planOf();
        $days = [MembershipTermDays::after($today, 3) => 1, MembershipTermDays::after($today, 6) => 4];
        $payers = [];
        foreach ($days as $due => $count) {
            for ($made = 0; $made < $count; $made++) {
                $payers[$due][] = $payer = $this->payer();
                $this->paidMembership($payer, $plan, MembershipTermDays::monthBefore($due), MembershipTermDays::after($due, -1));
            }
        }
        foreach (array_keys($days) as $due) {
            $this->onDay($due);
            $this->runHour();
        }
        [, $as] = $this->signedIn([Permission::MoneyBillingRunView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $page = fn (string $day): \Closure => fn (): array => (array) $this->callOperation('GET', '/api/v1/billingRuns?from='.$day.'&until='.$day, headers: $as)->assertStatus(200)->json('items');
        [$few, $many] = array_keys($days);
        $page($few)();

        $named = static fn (array $rows): array => array_values(array_unique(array_filter(array_map(static fn (array $row): ?string => $row['payer']['id'] ?? null, $rows))));
        foreach ($days as $due => $count) {
            $this->assertSame([], array_diff(array_map(static fn (Person $payer): string => $payer->public_id, $payers[$due]), $named($page($due)())), 'Each day names its payers.');
        }
        $this->assertSame($this->statementCount($page($few)), $this->statementCount($page($many)), 'A day of four payers costs what a day of one does.');
    }

    public function test_a_preset_lists_the_renewals_and_the_runs_its_two_days_list_and_without_either_the_days_are_needed(): void
    {
        $this->travelTo(CarbonImmutable::now()->startOfMonth()->addMonthNoOverflow()->addDays(9)->setTime(12, 0));
        $today = $this->billingToday();
        $due = MembershipTermDays::after($today, 3);
        $renewing = $this->paidMembership($this->payer(), $this->planOf(), MembershipTermDays::monthBefore($due), MembershipTermDays::after($today, 2));
        [, $as] = $this->signedIn([Permission::MoneyBillingRunView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MoneyAccountView]);
        $days = $this->app->make(OrganizationDays::class);
        $month = CarbonImmutable::parse($today);
        $read = fn (string $path): array => (array) $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->json();

        $preset = $read('/api/v1/upcomingRenewals?datePreset=thisMonth');
        $this->assertSame($read('/api/v1/upcomingRenewals?from='.$month->startOfMonth()->format('Y-m-d').'&until='.$month->endOfMonth()->format('Y-m-d')), $preset);
        $this->assertCount(1, $this->renewalsOf((array) $preset['items'], $renewing->public_id));
        $this->assertSame($read('/api/v1/billingRuns?from='.$days->day(-6).'&until='.$days->day()), $read('/api/v1/billingRuns?datePreset=last7Days'));
        $this->callOperation('GET', '/api/v1/billingRuns', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['from', 'until']]]);
        $this->callOperation('GET', '/api/v1/upcomingRenewals?datePreset=thisYear', headers: $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields.datePreset', 'Choose a range of '.ListUpcomingRenewalsRequest::MOST_DAYS.' days or fewer.');
    }

    public function test_people_are_filtered_by_their_saved_method_only_with_the_permission_to_view_it(): void
    {
        $tag = 'Method'.$this->ids->next()->value;
        $none = $this->people->person(name: "Sample {$tag} None");
        $chargeable = $this->people->person(name: "Sample {$tag} Chargeable");
        $this->savedFake($chargeable, $this->plugin);
        // Its row says No in every column of the payment settings, so no customer is offered it.
        $notOfferedPlugin = $this->fakePlugin();
        $notOffered = $this->people->person(name: "Sample {$tag} NotOffered");
        $this->savedFake($notOffered, $notOfferedPlugin);
        GivenPaymentPluginUses::remove($this->settings, $notOfferedPlugin);
        // Switched off while it keeps a method, as no admin can: written straight to its row, and the plugins
        // read again.
        $offPlugin = $this->fakePlugin();
        $off = $this->people->person(name: "Sample {$tag} Off");
        $this->savedFake($off, $offPlugin);
        GivenPaymentPluginUses::remove($this->settings, $offPlugin);
        DB::transaction(function () use ($offPlugin): void {
            $record = $this->stored(PluginRecord::class)->whereKey($offPlugin->recordId)->sole();
            $record->state = PluginState::Off;
            $record->save();
        });
        $this->fakePlugin();
        [, $as] = $this->signedIn([Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MoneyPaymentMethodView]);
        [, $blind] = $this->signedIn([Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $ids = function (string $value) use ($tag, $as): array {
            $items = $this->callOperation('GET', '/api/v1/people?search='.$tag.'&savedMethod='.$value.'&limit=50', headers: $as)->assertStatus(200)->json('items');
            $this->assertIsArray($items);
            $found = array_map(static fn (array $item): string => (string) $item['id'], $items);
            sort($found);

            return $found;
        };
        $sorted = static function (Person ...$people): array {
            $found = array_map(static fn (Person $person): string => $person->public_id, $people);
            sort($found);

            return $found;
        };

        $this->assertSame($sorted($none, $off), $ids('none'), 'A method whose plugin is off counts as none.');
        $this->assertSame($sorted($chargeable, $notOffered), $ids('chargeable'), 'A plugin no column offers still charges what it keeps.');
        $this->assertSame($sorted($notOffered, $off), $ids('notOfferedAtCheckout'), 'Only a method at a plugin no customer column names, one that is off included.');
        $this->callOperation('GET', '/api/v1/people/'.$none->public_id.'/neighbors?search='.$tag.'&savedMethod=none', headers: $as)->assertStatus(200);

        $this->callOperation('GET', '/api/v1/people?search='.$tag.'&savedMethod=none', headers: $blind)->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::MoneyPaymentMethodView->value);
        $this->callOperation('GET', '/api/v1/people/'.$none->public_id.'/neighbors?savedMethod=none', headers: $blind)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/people?search='.$tag, headers: $blind)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people?savedMethod=expired', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');

        $listing = $this->app->make(PersonListing::class);
        $one = $this->statementsOf(fn (): mixed => $listing->page(new PersonFilter(words: [$tag, 'None'], savedMethod: SavedMethodFilter::None), new PageRequest));
        $all = $this->statementsOf(fn (): mixed => $listing->page(new PersonFilter(words: [$tag], savedMethod: SavedMethodFilter::None), new PageRequest));
        $this->assertSame($one, $all, 'The filter costs no statement for each person.');
    }

    #[Group('slow')]
    public function test_a_payer_with_no_method_that_can_be_charged_is_told_once_and_one_billed_by_invoice_or_elsewhere_is_not(): void
    {
        $today = $this->billingToday();
        $this->settings->set(BillingSettings::CARD_EXPIRY_NOTICE_DAYS, 25);
        $due = MembershipTermDays::after($today, 20);
        $none = $this->payer(null);
        $this->paidMembership($none, $this->planOf(), MembershipTermDays::monthBefore($due), MembershipTermDays::after($due, -1));
        $charged = $this->payer();
        $this->paidMembership($charged, $this->planOf(), MembershipTermDays::monthBefore($due), MembershipTermDays::after($due, -1));
        $byInvoice = $this->payer(null);
        $this->app->make(RenewalsByInvoice::class)->change($this->paidMembership($byInvoice, $this->planOf(), MembershipTermDays::monthBefore($due), MembershipTermDays::after($due, -1)), true);
        $elsewhere = $this->payer(null);
        $this->app->make(MembershipRepository::class)->changeBiller($this->paidMembership($elsewhere, $this->planOf(), MembershipTermDays::monthBefore($due), MembershipTermDays::after($due, -1)), MembershipBiller::ImportSource);
        $later = $this->payer(null);
        $laterDue = MembershipTermDays::after($today, 40);
        $this->paidMembership($later, $this->planOf(), MembershipTermDays::monthBefore($laterDue), MembershipTermDays::after($laterDue, -1));
        $all = array_map(static fn (Person $person): string => $person->public_id, [$none, $charged, $byInvoice, $elsewhere, $later]);

        $this->announce();
        $this->announce();

        $this->assertSame([[BillingNotices::NO_SAVED_METHOD, $none->public_id, $due]], $this->noticesFor($all));
        $this->assertSame(1, DB::table('coming_charge_announcements')->where('type', 'noSavedMethod')->where('subject_id', $none->public_id)->count());
        $this->runNotices([$none->public_id]);
        $sent = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === BillingNotices::NO_SAVED_METHOD));
        $this->assertCount(1, $sent);
        $this->assertSame([$none->id, $due], [$sent[0]['target']->recipient->person?->id, $sent[0]['target']->parameters['renewsOn']]);
        $this->assertStringEndsWith('/portal', $sent[0]['target']->parameters['payAt']);

        $entry = $this->app->make(NotificationCatalogue::class)->find(BillingNotices::NO_SAVED_METHOD);
        $this->assertNotNull($entry);
        $this->assertFalse($entry->canBeTurnedOff);
        $reason = $this->app->make(NoSavedMethodReason::class);
        $target = new NotificationTarget(Recipient::person($none), ['subjectId' => $none->public_id, 'renewsOn' => $due]);
        $this->assertTrue($reason->isStillValid($entry, $target));
        $this->savedFake($none, $this->plugin);
        $this->assertFalse($reason->isStillValid($entry, $target), 'A payer who saved a method meanwhile is told nothing.');
    }

    #[Group('slow')]
    public function test_a_payer_with_no_method_whose_renewal_is_held_is_told_nothing(): void
    {
        $today = $this->billingToday();
        [$payer, , $heldOn] = $this->heldByLegacySubscription($this->payer(null), $today);
        $this->settings->set(BillingSettings::CARD_EXPIRY_NOTICE_DAYS, (int) CarbonImmutable::parse($today)->diffInDays(CarbonImmutable::parse($heldOn)) + 5);

        $this->announce();

        $this->assertSame([], $this->noticesFor([$payer->public_id]));
    }

    #[Group('slow')]
    public function test_a_saved_card_run_out_whose_renewal_is_held_is_told_nothing(): void
    {
        $today = $this->billingToday();
        $ended = CarbonImmutable::parse($today)->startOfMonth()->subMonth();
        $payer = $this->payer(null);
        $method = $this->payments->savedMethod($payer, $this->plugin, $this->fakeMethod('succeeded', (int) $ended->format('Y'), (int) $ended->format('n')));
        [, , $heldOn] = $this->heldByLegacySubscription($payer, $today);
        $this->settings->set(BillingSettings::CARD_EXPIRY_NOTICE_DAYS, (int) CarbonImmutable::parse($today)->diffInDays(CarbonImmutable::parse($heldOn)) + 5);

        $this->announce();

        $this->assertSame([], $this->noticesFor([$method->public_id]));
    }

    /**
     * A membership of a payer that a subscription at the payment company paid the term of, so the next
     * renewal is held, with the day that renewal falls due.
     *
     * @param  Person  $payer  The payer.
     * @param  string  $today  Today, `Y-m-d`: the day the term the subscription paid fell due.
     * @return array{0: Person, 1: Membership, 2: string}
     */
    private function heldByLegacySubscription(Person $payer, string $today): array
    {
        $this->onDay($today);
        $email = 'held-'.$this->ids->next()->value.'@example.org';
        $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(SignInAddressService::class)->changeOwnAddress($payer, $email)));
        $membership = $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $this->assertTrue($this->actors->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), fn (): true|Refusal => DB::transaction(fn (): true|Refusal => $this->app->make(SubscriptionReports::class)->record(
            $this->plugin,
            new SubscriptionReport(SubscriptionReportType::PaymentReceived, 'I-HELD-'.$this->ids->next()->value, CarbonImmutable::now()->toDateTimeImmutable(), 'PAY-HELD-'.$this->ids->next()->value, 'Completed', new Money(2500, self::CURRENCY), 1, $email),
        ))));
        $paidThrough = (string) $this->app->make(MembershipStatuses::class)->getDetailsByMembership([$membership])[$membership->id]->paidThrough();
        $this->assertGreaterThan($today, $paidThrough);

        return [$payer, $membership, MembershipTermDays::after($paidThrough, 1)];
    }

    /**
     * The renewals expected that bill a thing.
     *
     * @param  array<mixed>  $items  The list's items.
     * @param  string  $forId  The thing's public id.
     * @return list<array<string, mixed>>
     */
    private function renewalsOf(array $items, string $forId): array
    {
        /** @var list<array<string, mixed>> */
        return array_values(array_filter($items, static fn (mixed $item): bool => is_array($item) && in_array($forId, array_column((array) $item['things'], 'forId'), true)));
    }

    /**
     * How many statements something sends to the database.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /**
     * Run the daily announcer, as the scheduler does.
     */
    private function announce(): void
    {
        $this->actors->actingAs(FakeActorContext::job('scheduledJob:billing.announceComingCharges'), fn (): array => $this->app->make(ComingCharges::class)->announce());
    }

    /**
     * The billing notices waiting on the job queue about some subjects, in the order they were pushed.
     *
     * @param  list<string>  $subjectIds  The subjects' public ids.
     * @return list<array{0: string, 1: string, 2: string}> Each notice's key, subject and day.
     */
    private function noticesFor(array $subjectIds): array
    {
        $found = [];
        foreach (DB::table('jobs')->where('payload', 'like', '%SendBillingNotice%')->orderBy('id')->get(['payload']) as $row) {
            $command = unserialize((string) (json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? ''), ['allowed_classes' => [SendBillingNotice::class]]);
            if ($command instanceof SendBillingNotice && in_array($command->subjectId, $subjectIds, true)) {
                $found[] = [$command->notice, $command->subjectId, $command->renewsOn];
            }
        }

        return $found;
    }

    /**
     * Work the billing notices waiting about some subjects, as the worker would.
     *
     * @param  list<string>  $subjectIds  The subjects' public ids.
     */
    private function runNotices(array $subjectIds): void
    {
        foreach (DB::table('jobs')->where('payload', 'like', '%SendBillingNotice%')->orderBy('id')->get(['id', 'payload']) as $row) {
            $command = unserialize((string) (json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? ''), ['allowed_classes' => [SendBillingNotice::class]]);
            if ($command instanceof SendBillingNotice && in_array($command->subjectId, $subjectIds, true)) {
                DB::table('jobs')->where('id', $row->id)->delete();
                $command->handle($this->app->make(BillingNotices::class));
            }
        }
    }
}
