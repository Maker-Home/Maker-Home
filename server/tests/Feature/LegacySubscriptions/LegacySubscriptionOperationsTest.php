<?php

declare(strict_types=1);

namespace Tests\Feature\LegacySubscriptions;

use App\Contracts\Capabilities\SubscriptionReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\SubscriptionReportType;
use App\Enums\LegacySubscriptions\LegacySubscriptionLinkedBy;
use App\Enums\Memberships\PlanTerm;
use App\Models\Ledger\Payment;
use App\Models\LegacySubscriptions\HeldPayment;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Models\Memberships\Membership;
use App\Services\LegacySubscriptions\LegacySubscriptionPayments;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\MembershipFacts;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\TestPluginFolders;

/**
 * The legacy subscriptions tag's operations through the whole API layer (docs/design.md PAY-53, PAY-55,
 * PAY-56, PAY-58, PAY-59, R184, R308, SEC-10, SEC-59, SEC-62): the member reads their own subscription with
 * where their move to a saved method stands, its three steps each a day once done, and another person's is
 * not found; the account lists every subscription of its memberships, an ended one included; the admin
 * lists them by filter, reads their history, makes one, links one to another membership and records an end
 * no report gave, each with a recent reauthentication; a held payment is read and assigned once, which
 * records it and links its subscription; undeclared fields are refused and no answer may be stored.
 */
final class LegacySubscriptionOperationsTest extends LegacySubscriptionsTestCase
{
    public function test_a_member_reads_their_own_subscription_as_declared_and_another_person_s_is_refused(): void
    {
        ['person' => $person, 'membership' => $membership, 'email' => $email] = $this->member();
        $this->send($this->paymentReport('I-SUB-READ', 'PAY-READ-1', 2500, $email));
        $subscription = $this->subscription('I-SUB-READ');
        [, $own] = $this->signedIn(person: $person);
        [, $other] = $this->signedIn();
        $path = '/api/v1/legacySubscriptions/'.$subscription->public_id;
        $today = $this->app->make(MembershipDays::class)->today();

        $read = $this->callOperation('GET', $path, headers: $own)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('id', $subscription->public_id)->assertJsonPath('pluginId', $this->plugin->id->value)->assertJsonPath('companyReference', 'I-SUB-READ')
            ->assertJsonPath('payerEmail', $email)->assertJsonPath('person.id', $person->public_id)->assertJsonPath('membershipId', $membership->public_id)
            ->assertJsonPath('amount.amount', 2500)->assertJsonPath('intervalMonths', 1)->assertJsonPath('status', 'active')->assertJsonPath('paymentLate', false)
            ->assertJsonPath('linkedBy', 'email')->assertJsonPath('lastPaymentOn', $today)
            ->assertJsonPath('endedAt', null)->assertJsonPath('savedMethodOn', null)->assertJsonPath('canceledAtCompanyOn', null)->assertJsonPath('billedHereFrom', null)
            ->assertJsonPath('cancelUrl', TestPluginFolders::CANCEL_URL)->assertJsonPath('cancelInstructions', TestPluginFolders::CANCEL_INSTRUCTIONS)
            ->assertJsonMissingPath('endNote');
        $this->assertSame($today, MembershipTermDays::monthBefore((string) $read->json('nextPaymentExpectedOn')), 'The next payment is expected one interval after the last.');
        $this->callOperation('GET', $path, headers: $other)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/legacySubscriptions/'.$this->unknownId()->value, headers: $own)->assertStatus(403);
        $this->callOperation('GET', $path.'?moved=1', headers: $own)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        [, $token] = $this->signedInWithPersonalToken(person: $person);
        $this->callOperation('GET', $path, headers: $token)->assertStatus(200)->assertJsonPath('id', $subscription->public_id);
    }

    public function test_the_three_steps_of_the_move_are_each_a_day_once_done_and_worked_out_when_read(): void
    {
        ['person' => $person, 'membership' => $membership, 'email' => $email] = $this->member();
        $now = $this->app->make(ClockInterface::class)->now();
        $this->send($this->paymentReport('I-SUB-STEPS', 'PAY-STEPS-1', 2500, $email, $now->modify('-1 hour')));
        $subscription = $this->subscription('I-SUB-STEPS');
        [, $own] = $this->signedIn(person: $person);
        $path = '/api/v1/legacySubscriptions/'.$subscription->public_id;
        $days = $this->app->make(MembershipDays::class);

        $this->savedFake($person, $this->plugin);
        $this->callOperation('GET', $path, headers: $own)->assertStatus(200)->assertJsonPath('savedMethodOn', $days->today())
            ->assertJsonPath('canceledAtCompanyOn', null)->assertJsonPath('billedHereFrom', null);

        $this->send(new SubscriptionReport(SubscriptionReportType::Ended, 'I-SUB-STEPS', $now, companyStatus: 'subscr_cancel', payerAddress: $email));

        $this->callOperation('GET', $path, headers: $own)->assertStatus(200)->assertJsonPath('status', 'ended')->assertJsonPath('savedMethodOn', $days->today())
            ->assertJsonPath('canceledAtCompanyOn', $days->dayOf($now))->assertJsonPath('billedHereFrom', MembershipFacts::addDays((string) $this->paidThrough($membership), 1))
            ->assertJsonPath('nextPaymentExpectedOn', null)->assertJsonPath('paymentLate', false);
    }

    public function test_the_account_lists_every_subscription_of_its_memberships_an_ended_one_included(): void
    {
        ['person' => $person, 'email' => $email] = $this->member();
        $now = $this->app->make(ClockInterface::class)->now();
        $this->send($this->paymentReport('I-SUB-ACCOUNT', 'PAY-ACCOUNT-1', 2500, $email, $now->modify('-1 hour')));
        [, $own] = $this->signedIn(person: $person);
        $subscription = $this->subscription('I-SUB-ACCOUNT');

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/account', headers: $own)->assertStatus(200)
            ->assertJsonCount(1, 'legacySubscriptions')->assertJsonPath('legacySubscriptions.0.id', $subscription->public_id)->assertJsonPath('legacySubscriptions.0.status', 'active');
        $this->send(new SubscriptionReport(SubscriptionReportType::Ended, 'I-SUB-ACCOUNT', $now, companyStatus: 'subscr_cancel', payerAddress: $email));

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/account', headers: $own)->assertStatus(200)
            ->assertJsonCount(1, 'legacySubscriptions')->assertJsonPath('legacySubscriptions.0.status', 'ended');
        $other = $this->payer(null);
        [, $others] = $this->signedIn(person: $other);
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/account', headers: $others)->assertStatus(200)->assertJsonPath('legacySubscriptions', []);
    }

    public function test_an_admin_lists_the_subscriptions_by_filter_and_by_name_and_a_member_is_refused(): void
    {
        ['person' => $person, 'email' => $email] = $this->member();
        $this->send($this->paymentReport('I-SUB-LIST', 'PAY-LIST-1', 2500, $email));
        $subscription = $this->subscription('I-SUB-LIST');
        [, $admin] = $this->signedIn([Permission::MoneyLegacySubscriptionView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);
        [, $unnaming] = $this->signedIn([Permission::MoneyLegacySubscriptionView]);
        [, $member] = $this->signedIn(person: $person);
        $mine = '/api/v1/legacySubscriptions?personId='.$person->public_id;

        $this->callOperation('GET', $mine, headers: $admin)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $subscription->public_id)->assertJsonPath('nextCursor', null);
        $this->callOperation('GET', $mine.'&status=active&linkedBy=email&paymentLate=false', headers: $admin)->assertStatus(200)->assertJsonCount(1, 'items');
        $this->callOperation('GET', $mine.'&status=ended', headers: $admin)->assertStatus(200)->assertJsonCount(0, 'items');
        $this->callOperation('GET', $mine.'&linkedBy=import', headers: $admin)->assertStatus(200)->assertJsonCount(0, 'items');
        $this->callOperation('GET', $mine.'&paymentLate=true', headers: $admin)->assertStatus(200)->assertJsonCount(0, 'items');
        $this->callOperation('GET', $mine, headers: $unnaming)->assertStatus(200)->assertJsonCount(0, 'items');
        $this->callOperation('GET', $mine, headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', $mine.'&status=moved', headers: $admin)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('GET', $mine.'&late=1', headers: $admin)->assertStatus(400);

        $this->travel(40)->days();
        [, $admin] = $this->signedIn([Permission::MoneyLegacySubscriptionView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);
        $this->callOperation('GET', $mine.'&paymentLate=true', headers: $admin)->assertStatus(200)->assertJsonCount(1, 'items')->assertJsonPath('items.0.paymentLate', true);
    }

    public function test_a_subscription_s_history_is_listed_newest_first_and_another_person_s_is_refused(): void
    {
        ['person' => $person, 'email' => $email] = $this->member();
        $now = $this->app->make(ClockInterface::class)->now();
        $this->send($this->paymentReport('I-SUB-HISTORY', 'PAY-HISTORY-1', 2500, $email, $now->modify('-2 hours')));
        $this->send($this->paymentReport('I-SUB-HISTORY', 'PAY-HISTORY-2', 2500, $email, $now->modify('-1 hour')));
        $subscription = $this->subscription('I-SUB-HISTORY');
        [, $own] = $this->signedIn(person: $person);
        [, $other] = $this->signedIn();
        $path = '/api/v1/legacySubscriptions/'.$subscription->public_id.'/reports';

        $this->callOperation('GET', $path, headers: $own)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->assertJsonCount(2, 'items')
            ->assertJsonPath('items.0.paymentReference', 'PAY-HISTORY-2')->assertJsonPath('items.1.paymentReference', 'PAY-HISTORY-1')
            ->assertJsonPath('items.0.type', 'paymentReceived')->assertJsonPath('items.0.amount.amount', 2500);
        $this->callOperation('GET', $path.'?limit=1', headers: $own)->assertStatus(200)->assertJsonCount(1, 'items')->assertJsonPath('items.0.paymentReference', 'PAY-HISTORY-2');
        $this->callOperation('GET', $path, headers: $other)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', $path.'?type=paymentReceived', headers: $own)->assertStatus(400);
    }

    public function test_an_admin_makes_a_subscription_once_for_a_key_and_its_first_payment_matches_by_its_id(): void
    {
        ['person' => $person, 'membership' => $membership] = $this->member();
        [, $as] = $this->signedIn([Permission::MoneyLegacySubscriptionCreate, Permission::MoneyLegacySubscriptionEdit, Permission::MoneyLegacySubscriptionEnd, Permission::MoneyLegacySubscriptionView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);
        $body = ['pluginId' => $this->plugin->id->value, 'membershipId' => $membership->public_id, 'companyReference' => 'I-SUB-MADE', 'payerEmail' => 'other-'.$this->ids->next()->value.'@example.org', 'amount' => ['amount' => 2000, 'currency' => self::CURRENCY], 'intervalMonths' => 1];
        $headers = [...$as, 'Idempotency-Key' => 'make-'.$this->unknownId()->value];

        $made = $this->callOperationFromRead('POST', '/api/v1/legacySubscriptions', $body, $headers)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('linkedBy', 'admin')->assertJsonPath('person.id', $person->public_id)->assertJsonPath('amount.amount', 2000)->assertJsonPath('status', 'active');
        $this->callOperationFromRead('POST', '/api/v1/legacySubscriptions', $body, $headers)->assertStatus(201)->assertJsonPath('id', $made->json('id'));
        $this->assertSame(1, $this->stored(LegacySubscription::class)->where('company_reference', 'I-SUB-MADE')->count());
        $this->assertContains(['recent', 'createLegacySubscription'], array_map(static fn (array $asked): array => [$asked[0]->value, $asked[1]], $this->reauthentications->asked));
        $this->callOperationFromRead('POST', '/api/v1/legacySubscriptions', $body, $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadyAssigned');

        $this->send($this->paymentReport('I-SUB-MADE', 'PAY-MADE-1', 2000, null));
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', LegacySubscriptionPayments::reference($this->plugin, 'PAY-MADE-1'))->count(), 'The payment matches the subscription by its id.');
    }

    public function test_making_a_subscription_refuses_what_names_nothing_an_ended_membership_a_member_and_an_undeclared_field(): void
    {
        ['person' => $person, 'membership' => $membership] = $this->member();
        [, $as] = $this->signedIn([Permission::MoneyLegacySubscriptionCreate, Permission::MoneyLegacySubscriptionEdit, Permission::MoneyLegacySubscriptionEnd, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);
        [, $blind] = $this->signedIn([Permission::MoneyLegacySubscriptionCreate, Permission::MoneyLegacySubscriptionEdit, Permission::MoneyLegacySubscriptionEnd]);
        [, $member] = $this->signedIn(person: $person);
        $body = ['pluginId' => $this->plugin->id->value, 'membershipId' => $membership->public_id];
        $before = $this->stored(LegacySubscription::class)->where('membership_id', $membership->id)->count();

        $this->callOperationFromRead('POST', '/api/v1/legacySubscriptions', [...$body, 'pluginId' => $this->unknownId()->value], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('POST', '/api/v1/legacySubscriptions', [...$body, 'membershipId' => $this->unknownId()->value], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('POST', '/api/v1/legacySubscriptions', $body, $blind)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('POST', '/api/v1/legacySubscriptions', $body, $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('POST', '/api/v1/legacySubscriptions', [...$body, 'moved' => true], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationFromRead('POST', '/api/v1/legacySubscriptions', [...$body, 'companyReference' => '4111 1111 1111 1111'], $as)->assertStatus(400);
        $this->callOperationFromRead('POST', '/api/v1/legacySubscriptions', [...$body, 'amount' => ['amount' => -1, 'currency' => self::CURRENCY]], $as)->assertStatus(400);
        $ended = $this->endedMembership();
        $this->callOperationFromRead('POST', '/api/v1/legacySubscriptions', [...$body, 'membershipId' => $ended->public_id], $as)->assertStatus(409)->assertJsonPath('error.code', 'membershipEnded');

        $this->assertSame($before, $this->stored(LegacySubscription::class)->where('membership_id', $membership->id)->count());
    }

    public function test_an_admin_links_a_subscription_to_another_membership_and_its_next_payment_pays_that_one(): void
    {
        ['membership' => $first, 'email' => $email] = $this->member();
        ['person' => $second, 'membership' => $other] = $this->member();
        $this->send($this->paymentReport('I-SUB-RELINK', 'PAY-RELINK-1', 2500, $email));
        $subscription = $this->subscription('I-SUB-RELINK');
        [, $as] = $this->signedIn([Permission::MoneyLegacySubscriptionCreate, Permission::MoneyLegacySubscriptionEdit, Permission::MoneyLegacySubscriptionEnd, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);
        $path = '/api/v1/legacySubscriptions/'.$subscription->public_id.'/membership';
        $before = (string) $this->paidThrough($other);

        $this->callOperationFromRead('PUT', $path, ['membershipId' => $other->public_id], $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('membershipId', $other->public_id)->assertJsonPath('person.id', $second->public_id)->assertJsonPath('linkedBy', 'admin');
        $this->callOperationFromRead('PUT', $path, ['membershipId' => $other->public_id], $as)->assertStatus(200)->assertJsonPath('membershipId', $other->public_id);
        $this->assertContains(['recent', 'setLegacySubscriptionMembership'], array_map(static fn (array $asked): array => [$asked[0]->value, $asked[1]], $this->reauthentications->asked));
        $this->callOperationFromRead('PUT', $path, ['membershipId' => $this->unknownId()->value], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('PUT', $path, ['membershipId' => $first->public_id, 'note' => 'x'], $as)->assertStatus(400);

        $this->send($this->paymentReport('I-SUB-RELINK', 'PAY-RELINK-2', 2500, $email));
        $this->assertGreaterThan($before, (string) $this->paidThrough($other), 'The next payment pays the membership it is linked to now.');
    }

    public function test_an_admin_records_an_end_no_report_gave_which_does_what_the_company_s_report_does(): void
    {
        ['person' => $person, 'email' => $email] = $this->member();
        $now = $this->app->make(ClockInterface::class)->now();
        $this->send($this->paymentReport('I-SUB-HANDEND', 'PAY-HANDEND-1', 2500, $email, $now->modify('-3 days')));
        $subscription = $this->subscription('I-SUB-HANDEND');
        [, $as] = $this->signedIn([Permission::MoneyLegacySubscriptionCreate, Permission::MoneyLegacySubscriptionEdit, Permission::MoneyLegacySubscriptionEnd, Permission::MoneyLegacySubscriptionView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);
        [, $member] = $this->signedIn(person: $person);
        $path = '/api/v1/legacySubscriptions/'.$subscription->public_id.'/end';
        $days = $this->app->make(MembershipDays::class);
        $yesterday = MembershipTermDays::after($days->today(), -1);
        $steps = DB::table('notification_step_sends')->count();
        $told = count($this->notifier->sent);
        $messages = DB::table('messages')->where('person_id', $person->id)->count();

        $this->callOperationFromRead('POST', $path, ['endedOn' => $yesterday, 'note' => 'Seen canceled at the company.'], $member)->assertStatus(403);
        $this->callOperationFromRead('POST', $path, ['endedOn' => MembershipTermDays::after($days->today(), 1), 'note' => 'Tomorrow.'], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationFromRead('POST', $path, ['endedOn' => MembershipTermDays::after($days->today(), -5), 'note' => 'Too early.'], $as)->assertStatus(422)->assertJsonPath('error.code', 'paidAfterEnd');
        $this->callOperationFromRead('POST', $path, ['endedOn' => $yesterday], $as)->assertStatus(400);

        $ended = $this->callOperationFromRead('POST', $path, ['endedOn' => $yesterday, 'note' => 'Seen canceled at the company.'], $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('status', 'ended')->assertJsonPath('canceledAtCompanyOn', $yesterday)->assertJsonPath('endNote', 'Seen canceled at the company.');
        $this->callOperationFromRead('POST', $path, ['endedOn' => $days->today(), 'note' => 'Again.'], $as)->assertStatus(200)->assertJsonPath('endedAt', $ended->json('endedAt'))->assertJsonPath('canceledAtCompanyOn', $yesterday);
        $this->assertContains(['recent', 'endLegacySubscription'], array_map(static fn (array $asked): array => [$asked[0]->value, $asked[1]], $this->reauthentications->asked));
        $this->assertSame($steps, DB::table('notification_step_sends')->count(), 'Nothing is sent at the end.');
        $this->assertSame($told, count($this->notifier->sent), 'No notice is sent at the end.');
        $this->assertSame($messages, DB::table('messages')->where('person_id', $person->id)->count(), 'No message is the payer\'s at the end.');
        $this->callOperation('GET', '/api/v1/legacySubscriptions/'.$subscription->public_id, headers: $member)->assertStatus(200)->assertJsonPath('canceledAtCompanyOn', $yesterday)->assertJsonMissingPath('endNote');
    }

    public function test_a_held_payment_is_read_and_assigned_once_which_records_it_and_links_its_subscription(): void
    {
        ['person' => $person, 'membership' => $membership] = $this->member();
        $before = (string) $this->paidThrough($membership);
        $this->send($this->paymentReport('I-SUB-HELD', 'PAY-HELD-1', 2500, 'nobody-'.$this->ids->next()->value.'@example.org'));
        $held = $this->stored(HeldPayment::class)->where('payment_reference', 'PAY-HELD-1')->sole();
        [, $as] = $this->signedIn([Permission::MoneyHeldPaymentView, Permission::MoneyHeldPaymentAssign, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);
        [, $viewer] = $this->signedIn([Permission::MoneyHeldPaymentView]);
        $path = '/api/v1/heldPayments/'.$held->public_id;

        $this->callOperation('GET', $path, headers: $viewer)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('id', $held->public_id)->assertJsonPath('paymentReference', 'PAY-HELD-1')->assertJsonPath('reason', 'matchesNobody')
            ->assertJsonPath('amount.amount', 2500)->assertJsonPath('assignment', null)->assertJsonPath('givenBackAt', null);
        $this->callOperation('GET', '/api/v1/heldPayments/'.$this->unknownId()->value, headers: $viewer)->assertStatus(404);
        $this->callOperationFromRead('POST', $path.'/assign', ['membershipId' => $membership->public_id], $viewer)->assertStatus(403)->assertJsonPath('error.permission', 'money.heldPayment.assign');
        $headers = [...$as, 'Idempotency-Key' => 'assign-'.$this->unknownId()->value];

        $assigned = $this->callOperationFromRead('POST', $path.'/assign', ['membershipId' => $membership->public_id], $headers)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('assignment.membershipId', $membership->public_id);
        $this->callOperationFromRead('POST', $path.'/assign', ['membershipId' => $membership->public_id], $headers)->assertStatus(200)->assertJsonPath('assignment.paymentId', $assigned->json('assignment.paymentId'));
        $this->callOperationFromRead('POST', $path.'/assign', ['membershipId' => $membership->public_id], $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadyAssigned');
        $this->assertContains(['recent', 'assignHeldPayment'], array_map(static fn (array $asked): array => [$asked[0]->value, $asked[1]], $this->reauthentications->asked));

        $this->assertSame(1, $this->stored(Payment::class)->where('reference', LegacySubscriptionPayments::reference($this->plugin, 'PAY-HELD-1'))->count(), 'It is recorded once.');
        $this->assertGreaterThan($before, (string) $this->paidThrough($membership), 'It pays the membership\'s term.');
        $this->assertNull($this->unmatchedItem($held->public_id), 'It leaves the queue of unmatched payments.');
        $subscription = $this->subscription('I-SUB-HELD');
        $this->assertSame([$membership->id, $person->id, LegacySubscriptionLinkedBy::Admin], [$subscription->membership_id, $subscription->person_id, $subscription->linked_by]);
        $this->send($this->paymentReport('I-SUB-HELD', 'PAY-HELD-2', 2500, null));
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', LegacySubscriptionPayments::reference($this->plugin, 'PAY-HELD-2'))->count(), 'The next payment matches directly.');
        $this->assertSame(0, $this->stored(HeldPayment::class)->where('payment_reference', 'PAY-HELD-2')->count());
    }

    public function test_assigning_a_held_payment_refuses_a_membership_that_names_nothing_or_has_ended_and_an_undeclared_field(): void
    {
        ['membership' => $membership] = $this->member();
        $this->send($this->paymentReport('I-SUB-HELD-NO', 'PAY-HELD-NO', 2500, 'nobody-'.$this->ids->next()->value.'@example.org'));
        $held = $this->stored(HeldPayment::class)->where('payment_reference', 'PAY-HELD-NO')->sole();
        [, $as] = $this->signedIn([Permission::MoneyHeldPaymentAssign, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);
        [, $blind] = $this->signedIn([Permission::MoneyHeldPaymentAssign]);
        $ended = $this->endedMembership();
        $path = '/api/v1/heldPayments/'.$held->public_id.'/assign';

        $this->callOperationFromRead('POST', $path, ['membershipId' => $this->unknownId()->value], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('POST', $path, ['membershipId' => $membership->public_id], $blind)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('POST', $path, ['membershipId' => $ended->public_id], $as)->assertStatus(409)->assertJsonPath('error.code', 'membershipEnded');
        $this->callOperationFromRead('POST', $path, ['membershipId' => $membership->public_id, 'refund' => true], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');

        $this->assertTrue($this->stored(HeldPayment::class)->whereKey($held->id)->sole()->isHeld());
    }

    /**
     * A membership that ended yesterday: paid up to then, with that as its last day.
     */
    private function endedMembership(): Membership
    {
        $today = $this->app->make(MembershipDays::class)->today();
        $membership = $this->paidMembership($this->payer(null), $this->planOf(PlanTerm::Monthly), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static function () use ($membership, $today): bool {
            $membership->ends_on = MembershipTermDays::after($today, -1);

            return $membership->save();
        }));

        return $membership;
    }
}
