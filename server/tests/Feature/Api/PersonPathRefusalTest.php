<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Contracts\People\Guardianships;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\Suspensions;
use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\VisibleClassesOfMany;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Ledger\LedgerOutsideMethod;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Http\Requests\Messages\ChangePersonNotificationPreferenceRequest;
use App\Http\Resources\Memberships\Membership as MembershipAnswer;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Permissions\PermissionFunction;
use App\Support\ActedBy;
use App\Support\Contract\FieldPresence;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;
use App\Support\People\NewPerson;
use App\Support\Refusal;
use Database\Fixtures\LedgerFixture;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Feature\IntegrationKeys\IntegrationKeysTestCase;
use Tests\Support\Api\HidingPermissionAnswer;
use Tests\Support\FirstParty\MarkedFrontends;

/**
 * An operation about the person its path names refuses a caller who may not see what its answer needs of
 * that person as not permitted, exactly as it answers that caller an id that names nobody (docs/design.md
 * R129, SEC-10, SEC-28): the same bytes, before the input, the reauthentication or the operation's own
 * refusals are reached, and with nothing written, announced or kept behind it; with the role's powers live
 * or not; and with the same count of refusals against the caller. Each caller holds the operation's own
 * permission and not the view of what the answer needs. A caller who holds both is answered not found for
 * an id that names nobody.
 */
final class PersonPathRefusalTest extends IntegrationKeysTestCase
{
    private PersonFixture $people;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->people = $this->app->make(PersonFixture::class);
    }

    public function test_the_corrections_of_a_person_answer_a_hidden_person_as_an_unknown_id_and_change_nothing(): void
    {
        $key = $this->key(['members.person.edit', 'members.dateOfBirth.edit', 'members.legalName.edit', 'members.person.merge']);
        $hidden = $this->people->person();
        $other = $this->people->person();
        $calls = [
            'changePerson' => ['PATCH', '', ['phone' => '+1 555 010 0000']],
            'setPersonLegalName' => ['PUT', '/legalName', ['legalName' => 'Changed Name']],
            'changePersonDateOfBirth' => ['PUT', '/dateOfBirth', ['dateOfBirth' => '1990-01-01']],
            'mergePeople' => ['POST', '/merge', ['mergedPersonId' => $other->public_id]],
        ];
        foreach ($calls as $operation => [$method, $tail, $body]) {
            $entries = $this->entriesAbout($hidden);

            $badInput = $this->callOperation($method, '/api/v1/people/'.$hidden->public_id.$tail, ['undeclared' => true], $this->withKey($key['key']));
            $written = $this->callOperation($method, '/api/v1/people/'.$hidden->public_id.$tail, $body, $this->withKey($key['key']));
            $unknown = $this->callOperation($method, '/api/v1/people/'.$this->ids->next()->value.$tail, ['undeclared' => true], $this->withKey($key['key']));

            $this->assertSame($unknown->assertStatus(403)->getContent(), $badInput->getContent(), "{$operation} answers bad input about a hidden person as for nobody.");
            $this->assertSame($unknown->getContent(), $written->getContent(), "{$operation} answers a write about a hidden person as for nobody.");
            $this->assertSame($entries, $this->entriesAbout($hidden), "{$operation} writes no entry about the hidden person.");
        }
        $this->assertSame($hidden->display_name, $this->stored($hidden)->display_name);
        $this->assertNull($this->stored($other)->merged_into_person_id, 'Nobody was merged into the hidden person.');
    }

    public function test_a_suspension_asked_without_a_reauthentication_answers_a_hidden_person_as_an_unknown_id(): void
    {
        $as = $this->person([Permission::MembersPersonSuspend, Permission::MembersPersonReinstate]);
        $hidden = $this->people->person();
        $announced = count($this->hooks->announced);
        $this->reauthentications->given = false;

        $noReauthentication = $this->callOperation('POST', '/api/v1/people/'.$hidden->public_id.'/suspend', ['reason' => 'A reason.'], $as);
        $unknown = $this->callOperation('POST', '/api/v1/people/'.$this->ids->next()->value.'/suspend', ['reason' => 'A reason.'], $as);
        $this->reauthentications->given = true;
        $proven = $this->callOperation('POST', '/api/v1/people/'.$hidden->public_id.'/suspend', ['reason' => 'A reason.'], $as);

        $this->assertSame($unknown->assertStatus(403)->getContent(), $noReauthentication->getContent());
        $this->assertSame($unknown->getContent(), $proven->getContent());
        $this->assertSame(0, DB::table('suspensions')->where('person_id', $hidden->id)->count(), 'Nothing was written about the hidden person.');
        $this->assertCount($announced, $this->hooks->announced, 'Nothing was announced.');
    }

    public function test_ending_a_membership_answers_one_whose_holder_is_hidden_as_an_unknown_id(): void
    {
        $assigner = $this->people->person();
        $membership = $this->app->make(MembershipFixture::class)->assigned($assigner);
        $holder = $this->app->make(PersonRecords::class)->find((string) DB::table('people')->where('id', $membership->person_id)->value('public_id'));
        $this->assertInstanceOf(Person::class, $holder);
        $as = $this->person(self::everyPermissionOf([Area::Members], [Permission::MembersMembershipView]));
        $this->reauthentications->given = false;

        $noReauthentication = $this->callOperation('POST', '/api/v1/memberships/'.$membership->public_id.'/end', ['undeclared' => true], $as);
        $unknown = $this->callOperation('POST', '/api/v1/memberships/'.$this->ids->next()->value.'/end', ['undeclared' => true], $as);
        $this->reauthentications->given = true;
        $ended = $this->callOperation('POST', '/api/v1/memberships/'.$membership->public_id.'/end', ['reason' => 'A reason.'], $as);

        $this->assertSame($unknown->assertStatus(403)->getContent(), $noReauthentication->getContent());
        $this->assertSame($unknown->getContent(), $ended->getContent());
        $this->assertNull(DB::table('memberships')->where('id', $membership->id)->value('ends_on'), 'The membership was not ended.');
    }

    public function test_assigning_a_membership_to_a_hidden_person_is_answered_as_for_nobody_and_nothing_is_kept(): void
    {
        $plan = $this->app->make(MembershipFixture::class)->plan();
        $as = $this->person(self::everyPermissionOf([Area::Members]));
        $hidden = $this->people->person();
        $this->hiding()->hide($hidden->publicId(), VisibilityClass::Name);
        $body = static fn (string $personId): array => ['personId' => $personId, 'planId' => $plan->public_id, 'withoutCharge' => true, 'reason' => 'A reason.'];
        $retry = ['Idempotency-Key' => 'assign-'.$this->ids->next()->value];
        $entries = $this->entriesAbout($hidden);

        $first = $this->callOperation('POST', '/api/v1/memberships', $body($hidden->public_id), [...$as, ...$retry]);
        $again = $this->callOperation('POST', '/api/v1/memberships', $body($hidden->public_id), [...$as, ...$retry]);
        $nobody = $this->callOperation('POST', '/api/v1/memberships', $body($this->ids->next()->value), [...$as, 'Idempotency-Key' => 'assign-'.$this->ids->next()->value]);

        $this->assertSame('unknownReference', $nobody->assertStatus(422)->json('error.code'));
        $this->assertSame($nobody->getContent(), $first->getContent());
        $this->assertSame($nobody->getContent(), $again->getContent(), 'A refusal is not kept, so the retry is tried afresh and answered the same.');
        $this->assertSame(0, DB::table('memberships')->where('person_id', $hidden->id)->count());
        $this->assertSame($entries, $this->entriesAbout($hidden));
        $this->assertSame([], $this->announced(HookName::MembershipStarted));
        $this->assertSame(0, DB::table('idempotency_keys')->where('key', $retry['Idempotency-Key'])->count());
    }

    public function test_a_repeat_of_an_assignment_after_the_caller_lost_the_view_of_its_person_is_answered_as_for_nobody_and_assigns_nothing_more(): void
    {
        $plan = $this->app->make(MembershipFixture::class)->plan();
        $as = $this->person(self::everyPermissionOf([Area::Members]));
        $holder = $this->people->person();
        $hiding = $this->hiding();
        $body = static fn (string $personId): array => ['personId' => $personId, 'planId' => $plan->public_id, 'withoutCharge' => true, 'reason' => 'A reason.'];
        $retry = ['Idempotency-Key' => 'assign-'.$this->ids->next()->value];

        $first = $this->callOperation('POST', '/api/v1/memberships', $body($holder->public_id), [...$as, ...$retry])->assertStatus(201);
        $shown = $this->callOperation('POST', '/api/v1/memberships', $body($holder->public_id), [...$as, ...$retry]);
        $hiding->hide($holder->publicId(), VisibilityClass::Name);
        $again = $this->callOperation('POST', '/api/v1/memberships', $body($holder->public_id), [...$as, ...$retry]);
        $nobody = $this->callOperation('POST', '/api/v1/memberships', $body($this->ids->next()->value), [...$as, 'Idempotency-Key' => 'assign-'.$this->ids->next()->value]);

        $this->assertSame($first->getContent(), $shown->getContent(), 'A repeat is answered with the first answer while its person is shown.');
        $this->assertSame('unknownReference', $nobody->assertStatus(422)->json('error.code'));
        $this->assertSame($nobody->getContent(), $again->getContent(), 'A repeat after the view of its person was lost is answered as for nobody.');
        $this->assertSame(1, DB::table('memberships')->where('person_id', $holder->id)->count(), 'Nothing more is assigned.');
    }

    public function test_assigning_a_membership_asks_of_its_person_each_class_the_step_for_records_asks_of_a_membership(): void
    {
        $plan = $this->app->make(MembershipFixture::class)->plan();
        $as = $this->person(self::everyPermissionOf([Area::Members]));
        $body = static fn (string $personId): array => ['personId' => $personId, 'planId' => $plan->public_id, 'withoutCharge' => true, 'reason' => 'A reason.'];
        $hiding = $this->hiding();
        $nobody = $this->callOperation('POST', '/api/v1/memberships', $body($this->ids->next()->value), [...$as, 'Idempotency-Key' => 'assign-'.$this->ids->next()->value]);
        $classes = FieldPresence::classesToGive(MembershipAnswer::class);
        $this->assertNotSame([], $classes);

        foreach ($classes as $class) {
            $hidden = $this->people->person();
            $hiding->hide($hidden->publicId(), $class);

            $assigned = $this->callOperation('POST', '/api/v1/memberships', $body($hidden->public_id), [...$as, 'Idempotency-Key' => 'assign-'.$this->ids->next()->value]);

            $this->assertSame($nobody->assertStatus(422)->getContent(), $assigned->getContent(), "A person whose {$class->value} fields are hidden is answered as nobody.");
            $this->assertSame(0, DB::table('memberships')->where('person_id', $hidden->id)->count());
        }
    }

    public function test_a_persons_memberships_and_possible_duplicates_answer_a_hidden_person_as_an_unknown_id(): void
    {
        $memberships = $this->key(['members.membership.view', 'members.freeMonthGrant.view']);
        $list = $this->key(['members.person.identify', 'members.personList.view']);
        $holder = $this->people->person();
        $this->app->make(MembershipFixture::class)->inGoodStanding(null, $holder);

        foreach ([[$memberships, '/memberships?limit=1'], [$list, '/possibleDuplicates?limit=1']] as [$key, $tail]) {
            $hidden = $this->callOperation('GET', '/api/v1/people/'.$holder->public_id.$tail, headers: $this->withKey($key['key']));
            $unknown = $this->callOperation('GET', '/api/v1/people/'.$this->ids->next()->value.$tail, headers: $this->withKey($key['key']));

            $this->assertSame($unknown->assertStatus(403)->getContent(), $hidden->getContent(), $tail);
        }
    }

    public function test_a_persons_invoices_payments_and_balance_answer_a_hidden_person_as_an_unknown_id(): void
    {
        $admin = $this->people->withSignIn();
        $as = $this->person([...self::everyPermissionOf([Area::Money]), Permission::MembersPersonView], true, $admin);
        $nameBlind = $this->people->withSignIn();
        $moneyBlind = $this->people->withSignIn();
        $blind = [
            [$this->person(self::everyPermissionOf([Area::Money]), true, $nameBlind), $nameBlind],
            [$this->person([...self::everyPermissionOf([Area::Money], [Permission::MoneyAccountView]), Permission::MembersPersonView], true, $moneyBlind), $moneyBlind],
        ];
        $payer = $this->people->person();
        $shown = $this->people->person();
        $ledger = $this->app->make(LedgerFixture::class);
        foreach ([$payer, $shown] as $paying) {
            $ledger->pay($ledger->invoice($paying, [500]));
        }

        // The lists declare that they name the person and ask for the money in their controllers.
        foreach (['/invoices?limit=1', '/payments?limit=1'] as $tail) {
            foreach ($blind as [$blindAs, $blindAdmin]) {
                $subject = 'person:'.$blindAdmin->public_id;
                $before = $this->refusals($subject);
                $hidden = $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.$tail, headers: $blindAs);
                $afterHidden = $this->refusals($subject);
                $unknown = $this->callOperation('GET', '/api/v1/people/'.$this->ids->next()->value.$tail, headers: $blindAs);

                $this->assertSame($unknown->assertStatus(403)->getContent(), $hidden->getContent(), $tail);
                $this->assertSame([$before + 1, $afterHidden + 1], [$afterHidden, $this->refusals($subject)], "{$tail}: a hidden person and an unknown id each count one refusal.");
            }
            $this->callOperation('GET', '/api/v1/people/'.$shown->public_id.$tail, headers: $as)->assertStatus(200);
        }
        // The balance is a field of the person's record, of the class of their money.
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id, headers: $blind[1][0])->assertStatus(200)->assertJsonMissingPath('balance');
        $this->callOperation('GET', '/api/v1/people/'.$shown->public_id, headers: $as)->assertStatus(200)->assertJsonPath('balance.owed.amount', 0);
        $this->assertSame($this->callOperation('GET', '/api/v1/people/'.$this->ids->next()->value, headers: $blind[0][0])->assertStatus(403)->getContent(), $this->callOperation('GET', '/api/v1/people/'.$payer->public_id, headers: $blind[0][0])->getContent());
    }

    public function test_a_payers_invoice_payment_and_balance_answer_a_caller_who_may_not_name_the_payer_as_an_unknown_id(): void
    {
        $as = $this->person(self::everyPermissionOf([Area::Money]));
        $naming = $this->person([...self::everyPermissionOf([Area::Money]), Permission::MembersPersonView]);
        $payer = $this->people->person(name: 'Named Payer');
        $ledger = $this->app->make(LedgerFixture::class);
        $invoice = $ledger->invoice($payer, [700]);
        $payment = $ledger->pay($invoice);

        foreach (['/invoices/'.$invoice->public_id => '/invoices/', '/payments/'.$payment->public_id => '/payments/'] as $path => $type) {
            $hidden = $this->callOperation('GET', '/api/v1'.$path, headers: $as);
            $unknown = $this->callOperation('GET', '/api/v1'.$type.$this->ids->next()->value, headers: $as);
            $named = $this->callOperation('GET', '/api/v1'.$path, headers: $naming)->assertStatus(200);

            $this->assertSame($unknown->assertStatus(403)->getContent(), $hidden->getContent(), $path);
            $this->assertSame(['id' => $payer->public_id, 'name' => 'Named Payer'], ApiTestCase::withoutTags($named->json('payer')), "{$path} names the payer whole.");
        }
        // The balance comes with the person's record, which a caller who may not name the person is not given.
        $hidden = $this->callOperation('GET', '/api/v1/people/'.$payer->public_id, headers: $as);
        $this->assertSame($this->callOperation('GET', '/api/v1/people/'.$this->ids->next()->value, headers: $as)->assertStatus(403)->getContent(), $hidden->getContent());
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id, headers: $naming)->assertStatus(200)->assertJsonPath('displayName', 'Named Payer')->assertJsonPath('balance.owed.amount', 0);
    }

    public function test_raising_an_invoice_to_a_payer_the_caller_may_not_be_given_is_answered_as_for_nobody_and_nothing_is_kept(): void
    {
        $currency = $this->app->make(LedgerReader::class)->currency();
        $as = $this->person([...self::everyPermissionOf([Area::Money]), Permission::MembersPersonView]);
        $nameHidden = $this->people->person();
        $moneyHidden = $this->people->person();
        $hiding = $this->hiding();
        $hiding->hide($nameHidden->publicId(), VisibilityClass::Name);
        $hiding->hide($moneyHidden->publicId(), VisibilityClass::Money);
        $body = static fn (string $personId): array => ['personId' => $personId, 'lines' => [['type' => 'fee', 'words' => 'A fee', 'amount' => ['amount' => 900, 'currency' => $currency]]], 'reason' => 'A fee.'];
        $nobody = $this->callOperation('POST', '/api/v1/invoices', $body($this->ids->next()->value), [...$as, 'Idempotency-Key' => 'raise-'.$this->ids->next()->value]);
        $this->assertSame('unknownReference', $nobody->assertStatus(422)->json('error.code'));

        foreach ([$nameHidden, $moneyHidden] as $payer) {
            $retry = ['Idempotency-Key' => 'raise-'.$this->ids->next()->value];
            $rows = $this->rowCounts();

            $first = $this->callOperation('POST', '/api/v1/invoices', $body($payer->public_id), [...$as, ...$retry]);
            $again = $this->callOperation('POST', '/api/v1/invoices', $body($payer->public_id), [...$as, ...$retry]);

            $this->assertSame($nobody->getContent(), $first->getContent());
            $this->assertSame($nobody->getContent(), $again->getContent(), 'A refusal is not kept, so the retry is tried afresh and answered the same.');
            $this->assertSame(0, DB::table('invoices')->where('payer_person_id', $payer->id)->count());
            $this->assertSame($rows, $this->rowCounts(), 'No invoice, job, audit entry, hook or kept answer.');
        }
    }

    public function test_the_ledgers_writes_about_a_payer_whose_money_is_hidden_are_answered_as_for_an_unknown_id_and_leave_nothing(): void
    {
        $admin = $this->people->withSignIn();
        $as = $this->person([...self::everyPermissionOf([Area::Money], [Permission::MoneyAccountView]), Permission::MembersPersonView], true, $admin);
        $subject = 'person:'.$admin->public_id;
        $ledger = $this->app->make(LedgerFixture::class);
        $payer = $this->people->person();
        $invoice = $ledger->invoice($payer, [1000]);
        $credited = $ledger->invoice($payer, [400]);
        $ledger->pay($credited, 900);
        $line = $this->app->make(LedgerReader::class)->linesOf($invoice)[0];
        $order = $this->app->make(Ledger::class)->orderPayout($payer, $ledger->money(200), LedgerOutsideMethod::Check, null, ActedBy::person($admin));
        $this->assertInstanceOf(CreditPayoutOrder::class, $order);
        $money = $ledger->money(100);
        $amount = ['amount' => $money->amount, 'currency' => $money->currency];
        $calls = [
            'createInvoiceAdjustment' => ['/invoices/', $invoice->public_id, '/adjustments', ['type' => 'waive', 'lineId' => $line->public_id, 'amount' => $amount, 'reason' => 'Goodwill.']],
            'recordOutsidePayment' => ['/invoices/', $invoice->public_id, '/payments', ['method' => 'cash', 'amount' => $amount, 'receivedOn' => $ledger->day(0)]],
            'orderCreditPayout' => ['/people/', $payer->public_id, '/creditPayoutOrders', ['amount' => $amount, 'method' => 'check']],
            'confirmCreditPayout' => ['/creditPayoutOrders/', $order->public_id, '/confirm', null],
        ];
        foreach ($calls as $operation => [$type, $id, $tail, $body]) {
            $rows = $this->rowCounts();
            $before = $this->refusals($subject);

            $badInput = $this->callOperation('POST', '/api/v1'.$type.$id.$tail, ['undeclared' => true], $as);
            $written = $this->callOperation('POST', '/api/v1'.$type.$id.$tail, $body, [...$as, 'Idempotency-Key' => $operation.'-'.$this->ids->next()->value]);
            $afterHidden = $this->refusals($subject);
            $unknown = $this->callOperation('POST', '/api/v1'.$type.$this->ids->next()->value.$tail, ['undeclared' => true], $as);

            $this->assertSame($unknown->assertStatus(403)->getContent(), $badInput->getContent(), "{$operation} answers bad input about a hidden payer as for nobody.");
            $this->assertSame($unknown->getContent(), $written->getContent(), "{$operation} answers a write about a hidden payer as for nobody.");
            $this->assertSame([$before + 2, $afterHidden + 1], [$afterHidden, $this->refusals($subject)], "{$operation} counts one refusal for each call, as an unknown id is counted.");
            $this->assertSame($rows, $this->rowCounts(), "{$operation} leaves no row, job, hook or kept answer.");
        }
    }

    public function test_the_writes_and_the_list_a_key_makes_about_a_person_it_may_not_name_are_answered_as_for_an_unknown_id_and_leave_nothing(): void
    {
        $key = $this->key(['members.guardian.create', 'members.guardian.delete', 'messages.message.view', 'members.person.edit']);
        $as = $this->withKey($key['key']);
        $child = $this->people->person(12);
        $guardian = $this->people->person(44);
        $guarded = $this->people->person(10);
        $this->assertTrue($this->app->make(Guardianships::class)->add($guardian, $guarded));
        $unknown = $this->ids->next()->value;
        $calls = [
            'addGuardian' => ['POST', $child->public_id.'/guardians', $unknown.'/guardians'],
            'removeGuardian' => ['DELETE', $guarded->public_id.'/guardians/'.$guardian->public_id, $unknown.'/guardians/'.$guardian->public_id],
            'sendEmailConfirmationLink' => ['POST', $child->public_id.'/sendEmailConfirmationLink', $unknown.'/sendEmailConfirmationLink'],
            'listPersonMessages' => ['GET', $guarded->public_id.'/messages?limit=1', $unknown.'/messages?limit=1'],
        ];
        foreach ($calls as $operation => [$method, $hidden, $nobody]) {
            $rows = $this->rowCounts();
            $retry = $method === 'POST' ? ['Idempotency-Key' => $operation.'-'.$this->ids->next()->value] : [];
            $bad = $method === 'GET' ? [$hidden.'&undeclared=1', null] : [$hidden, ['undeclared' => true]];

            $badInput = $this->callOperation($method, '/api/v1/people/'.$bad[0], $bad[1], $as);
            $written = $this->callOperation($method, '/api/v1/people/'.$hidden, null, [...$as, ...$retry]);
            $unknownId = $this->callOperation($method, '/api/v1/people/'.$nobody, null, $as);

            $this->assertSame($unknownId->assertStatus(403)->getContent(), $badInput->getContent(), "{$operation} answers bad input about a hidden person as for nobody.");
            $this->assertSame($unknownId->getContent(), $written->getContent(), "{$operation} answers a call about a hidden person as for nobody.");
            $this->assertSame($rows, $this->rowCounts(), "{$operation} leaves no row, job, hook or kept answer.");
        }
        $this->assertSame([], array_map(static fn (Person $one): string => $one->public_id, $this->app->make(Guardianships::class)->guardiansOf($child)), 'Nobody was made a guardian.');
        $this->assertSame([$guardian->public_id], array_map(static fn (Person $one): string => $one->public_id, $this->app->make(Guardianships::class)->guardiansOf($guarded)), 'The guardian was not removed.');
    }

    public function test_the_writes_a_holder_of_a_permission_apart_makes_about_a_person_they_may_not_name_are_answered_as_for_an_unknown_id_with_or_without_a_reauthentication(): void
    {
        $as = $this->person([Permission::MembersPersonSuspend, Permission::MembersPersonReinstate, Permission::MembersPersonChangeSignInAddress, Permission::MembersSecondFactorReset]);
        $hidden = $this->people->withSignIn();
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Suspensions::class)->suspend($hidden, 'A reason.', ActedBy::person($this->people->person())));
        $calls = [
            'reinstatePerson' => ['POST', '/reinstate', null],
            'changeSignInAddressForPerson' => ['POST', '/changeSignInAddress', ['newAddress' => 'changed-'.$this->ids->next()->value.'@example.org', 'idTypeSeen' => 'Passport']],
            'resetSecondFactor' => ['POST', '/secondFactors/reset', null],
        ];
        foreach ($calls as $operation => [$method, $tail, $body]) {
            $rows = $this->rowCounts();
            $retry = $operation === 'changeSignInAddressForPerson' ? ['Idempotency-Key' => $operation.'-'.$this->ids->next()->value] : [];
            $this->reauthentications->given = false;

            $noReauthentication = $this->callOperation($method, '/api/v1/people/'.$hidden->public_id.$tail, ['undeclared' => true], $as);
            $unknown = $this->callOperation($method, '/api/v1/people/'.$this->ids->next()->value.$tail, ['undeclared' => true], $as);
            $this->reauthentications->given = true;
            $proven = $this->callOperation($method, '/api/v1/people/'.$hidden->public_id.$tail, $body, [...$as, ...$retry]);

            $this->assertSame($unknown->assertStatus(403)->getContent(), $noReauthentication->getContent(), "{$operation} answers a hidden person without a reauthentication as for nobody.");
            $this->assertSame($unknown->getContent(), $proven->getContent(), "{$operation} answers a hidden person with a reauthentication as for nobody.");
            $this->assertSame($rows, $this->rowCounts(), "{$operation} leaves no row, job, hook or kept answer.");
        }
        $this->assertTrue($this->app->make(Suspensions::class)->isSuspended($hidden), 'The suspension still holds.');
    }

    public function test_the_profile_photo_and_notification_operations_an_admin_calls_about_a_hidden_person_are_answered_as_for_an_unknown_id_and_leave_nothing(): void
    {
        $admin = $this->people->withSignIn();
        $as = $this->person(self::everyPermissionOf([Area::Members, Area::Messages], [Permission::MembersPersonView, Permission::MessagesMessageView]), person: $admin);
        $hidden = $this->people->person();
        $calls = [
            'setPersonProfileFields' => ['PUT', '/profileFields', ['values' => [['fieldKey' => 'skills', 'value' => 'Welding']]]],
            'removePersonPhoto' => ['DELETE', '/photo', null],
            'readPersonPhoto' => ['GET', '/photo', null],
            'listPersonNotificationPreferences' => ['GET', '/notificationPreferences?limit=1', null],
            'readPersonTextConsent' => ['GET', '/textConsent', null],
            'withdrawTextConsent' => ['DELETE', '/textConsent', null],
        ];
        foreach ($calls as $operation => [$method, $tail, $body]) {
            $this->assertAnsweredAsForNobody($operation, $method, $hidden, $tail, $body, $as, $admin);
        }

        $rows = $this->rowCounts();
        $picture = "\x89PNG\r\n\x1A\n\0\0\0\rIHDR".random_bytes(200);
        $put = $this->callOperationWithBody('PUT', '/api/v1/people/'.$hidden->public_id.'/photo', $picture, 'image/png', $as);
        $unknown = $this->callOperationWithBody('PUT', '/api/v1/people/'.$this->ids->next()->value.'/photo', $picture, 'image/png', $as);
        $this->assertSame($unknown->assertStatus(403)->getContent(), $put->getContent(), 'setPersonPhoto answers a hidden person as for nobody.');
        $this->assertSame($rows, $this->rowCounts(), 'setPersonPhoto leaves no row, file, job, hook or kept answer.');
    }

    public function test_the_operations_on_a_persons_own_choices_answer_them_as_an_unknown_id_where_their_own_fields_are_hidden_and_leave_nothing(): void
    {
        $self = $this->people->withSignIn();
        $as = $this->callers->signedIn($self)['headers'];
        $notification = 'test.hiddenChoice'.ucfirst(strtr(bin2hex(random_bytes(6)), '0123456789', 'ghijklmnop'));
        $this->app->make(NotificationCatalogue::class)->declare(new NotificationEntry(
            key: $notification,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: true,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long('About {name}', 'Hello {name}.'), Wording::short('Hello {name}.')],
            samples: ['name' => 'Sample Person'],
        ));
        $path = '/api/v1/people/'.$self->public_id.'/notificationPreferences/'.$notification;
        $this->callOperation('PUT', $path, ['channels' => ['email']], $this->withRowTagOf('/api/v1/people/'.$self->public_id.'/notificationPreferences?limit=200', 'notificationKey', $notification, $as))->assertStatus(200);
        $this->app->forgetInstance(ChangePersonNotificationPreferenceRequest::class);
        $this->hiding()->hide($self->publicId(), VisibilityClass::Name, VisibilityClass::Profile, VisibilityClass::Messages);
        $calls = [
            // Switched off with the website directory's routes (routes/api/personProfile.php).
            // 'readWebsiteDirectoryListing' => ['GET', '/websiteDirectoryListing', null],
            // 'changeWebsiteDirectoryListing' => ['PUT', '/websiteDirectoryListing', ['listed' => true, 'showPhoto' => true, 'shownFields' => []]],
            'changePersonNotificationPreference' => ['PUT', '/notificationPreferences/'.$notification, ['channels' => ['chatDirectMessage']]],
            'giveTextConsent' => ['PUT', '/textConsent', ['phone' => '+1 555 010 4477', 'wordingVersion' => '3f9a0c1d2b4e5f60']],
            'beginPhoneConfirmation' => ['POST', '/phoneConfirmations', null],
        ];
        foreach ($calls as $operation => [$method, $tail, $body]) {
            $this->assertAnsweredAsForNobody($operation, $method, $self, $tail, $body, $as, $self);
        }
        $this->assertSame(0, DB::table('website_directory_listings')->where('person_id', $self->id)->count(), 'The person was not listed.');
    }

    public function test_answering_a_phone_code_through_a_frontend_answers_a_person_whose_own_fields_are_hidden_as_an_unknown_id_and_leaves_nothing(): void
    {
        $this->app->make('config')->set('session.driver', 'database');
        $frontends = $this->app->make(MarkedFrontends::class);
        $frontend = $frontends->make();
        $signedIn = $this->callers->signedIn($this->people->withSignIn());
        $self = $signedIn['person'];
        $as = $frontend->headers($frontends->signedInHandle($frontend, $signedIn['session']), $signedIn['headers']);
        $this->hiding()->hide($self->publicId(), VisibilityClass::Name, VisibilityClass::Profile, VisibilityClass::Messages);

        $this->assertAnsweredAsForNobody('answerPhoneConfirmation', 'POST', $self, '/phoneConfirmations/answer', ['code' => '123456'], $as, $self);
    }

    public function test_a_merge_with_a_sign_in_into_a_person_the_caller_may_not_name_is_answered_as_for_an_unknown_id_and_merges_nothing(): void
    {
        $as = $this->person([Permission::MembersPersonMergeWithSignIn]);
        $hidden = $this->people->withSignIn();
        $merged = $this->people->person();
        $body = ['mergedPersonId' => $merged->public_id, 'keepSignInOfPersonId' => $hidden->public_id];
        $rows = $this->rowCounts();
        $this->reauthentications->given = false;

        $noReauthentication = $this->callOperation('POST', '/api/v1/people/'.$hidden->public_id.'/mergeWithSignIn', ['undeclared' => true], $as);
        $unknown = $this->callOperation('POST', '/api/v1/people/'.$this->ids->next()->value.'/mergeWithSignIn', ['undeclared' => true], $as);
        $this->reauthentications->given = true;
        $proven = $this->callOperation('POST', '/api/v1/people/'.$hidden->public_id.'/mergeWithSignIn', $body, $as);

        $this->assertSame($unknown->assertStatus(403)->getContent(), $noReauthentication->getContent());
        $this->assertSame($unknown->getContent(), $proven->getContent());
        $this->assertNull($this->stored($merged)->merged_into_person_id, 'Nothing was merged.');
        $this->assertSame($rows, $this->rowCounts(), 'No row, job, hook or kept answer.');
    }

    public function test_a_merge_that_names_in_its_body_a_person_the_caller_may_not_name_is_answered_as_for_an_unknown_id_and_merges_nothing(): void
    {
        $as = $this->person(self::everyPermissionOf([Area::Members]));
        $kept = $this->people->withSignIn();
        $plainKept = $this->people->person();
        $hidden = $this->people->person();
        $this->hiding()->hide($hidden->publicId(), VisibilityClass::Name);
        $unknown = $this->ids->next()->value;
        $calls = [
            'mergePeople' => ['/api/v1/people/'.$plainKept->public_id.'/merge', static fn (string $id): array => ['mergedPersonId' => $id]],
            'mergePeopleWithSignIn' => ['/api/v1/people/'.$kept->public_id.'/mergeWithSignIn', static fn (string $id): array => ['mergedPersonId' => $id, 'keepSignInOfPersonId' => $kept->public_id]],
        ];
        foreach ($calls as $operation => [$path, $body]) {
            $tagged = $this->withTagOf(dirname($path), $as);
            $rows = $this->rowCounts();

            $nobody = $this->callOperation('POST', $path, $body($unknown), $tagged);
            $merged = $this->callOperation('POST', $path, $body($hidden->public_id), $tagged);

            $this->assertSame('unknownReference', $nobody->assertStatus(422)->json('error.code'), $operation);
            $this->assertSame($nobody->getContent(), $merged->getContent(), "{$operation} answers a hidden person in its body as for nobody.");
            $this->assertSame($rows, $this->rowCounts(), "{$operation} leaves no row, job, hook or kept answer.");
        }
        $this->assertNull($this->stored($hidden)->merged_into_person_id, 'The hidden person was not merged.');
    }

    public function test_a_persons_possible_duplicates_leave_out_the_people_the_caller_may_not_name_before_the_page_is_cut(): void
    {
        $person = $this->people->person();
        $email = $this->app->make(PersonRecords::class)->email($person)?->value;
        $this->assertIsString($email);
        $hiding = $this->hiding();
        foreach (['First Look-alike', 'Second Look-alike'] as $name) {
            $hiding->hide($this->app->make(PersonRecords::class)->create(new NewPerson(legalName: $name, email: $email))->publicId(), VisibilityClass::Name);
        }
        $as = $this->person([Permission::MembersPersonListView, Permission::MembersPersonView]);

        $page = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/possibleDuplicates?limit=1', headers: $as)->assertStatus(200);

        $this->assertSame([], $page->json('items'));
        $this->assertNull($page->json('nextCursor'), 'No page is left for the people the caller may not name.');
    }

    public function test_a_holder_of_the_role_view_whose_powers_lapsed_is_answered_as_for_an_unknown_id(): void
    {
        $lapsed = $this->person(self::everyPermissionOf([Area::System]), false);
        $naming = $this->person([...self::everyPermissionOf([Area::System]), Permission::MembersPersonView], false);
        $somebody = $this->people->person();

        foreach (['/permissions'] as $tail) {
            $hidden = $this->callOperation('GET', '/api/v1/people/'.$somebody->public_id.$tail, headers: $lapsed);
            $unknown = $this->callOperation('GET', '/api/v1/people/'.$this->ids->next()->value.$tail, headers: $lapsed);
            $wouldSee = $this->callOperation('GET', '/api/v1/people/'.$somebody->public_id.$tail, headers: $naming);

            $this->assertSame($unknown->assertStatus(403)->getContent(), $hidden->getContent(), $tail);
            $this->assertSame('secondFactorNeeded', $wouldSee->json('error.code'), 'Only a caller whose roles would show the person is told to give the second factor.');
        }
    }

    public function test_a_hidden_person_and_an_unknown_id_each_count_one_refusal_against_the_caller(): void
    {
        $key = $this->key(['members.dateOfBirth.edit', 'members.legalName.edit']);
        $hidden = $this->people->person();
        $subject = 'integrationKey:'.$key['id'];

        $before = $this->refusals($subject);
        $this->callOperation('PUT', '/api/v1/people/'.$hidden->public_id.'/legalName', ['legalName' => 'A Name'], $this->withKey($key['key']))->assertStatus(403);
        $afterHidden = $this->refusals($subject);
        $this->callOperation('PUT', '/api/v1/people/'.$this->ids->next()->value.'/legalName', ['legalName' => 'A Name'], $this->withKey($key['key']))->assertStatus(403);

        $this->assertSame($before + 1, $afterHidden);
        $this->assertSame($afterHidden + 1, $this->refusals($subject), 'An id that names nobody is counted as a hidden one is.');
    }

    public function test_a_household_whose_answer_is_withheld_and_an_unknown_id_each_count_one_refusal_against_the_caller(): void
    {
        $key = $this->key(['members.membership.view', 'members.freeMonthGrant.view']);
        $household = $this->people->household()['household'];
        $subject = 'integrationKey:'.$key['id'];

        $before = $this->refusals($subject);
        $withheld = $this->callOperation('GET', '/api/v1/households/'.$household->public_id, headers: $this->withKey($key['key']));
        $afterWithheld = $this->refusals($subject);
        $unknown = $this->callOperation('GET', '/api/v1/households/'.$this->ids->next()->value, headers: $this->withKey($key['key']));

        $this->assertSame($unknown->assertStatus(403)->getContent(), $withheld->getContent());
        $this->assertSame([$before + 1, $afterWithheld + 1], [$afterWithheld, $this->refusals($subject)], 'A household the answer writer withholds is counted as an unknown id is.');
    }

    public function test_a_caller_who_sees_the_person_is_answered_not_found_for_nobody_and_a_member_is_refused_for_a_stranger_and_for_nobody_alike(): void
    {
        $as = $this->person([Permission::MembersPersonEdit, Permission::MembersPersonView]);
        $member = $this->people->withSignIn();
        $asMember = $this->callers->signedIn($member)['headers'];
        $stranger = $this->people->person();

        $this->callOperation('PATCH', '/api/v1/people/'.$this->ids->next()->value, ['phone' => '+1 555 010 0000'], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $refused = $this->callOperation('PATCH', '/api/v1/people/'.$stranger->public_id, ['phone' => '+1 555 010 0000'], $asMember)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $nobody = $this->callOperation('PATCH', '/api/v1/people/'.$this->ids->next()->value, ['phone' => '+1 555 010 0000'], $asMember)->assertStatus(403);
        $this->assertSame($nobody->getContent(), $refused->getContent());
    }

    public function test_a_guardian_reads_their_child_without_the_childs_other_guardian_they_may_not_name(): void
    {
        $guardian = $this->people->withSignIn(42);
        $other = $this->people->person(45);
        $child = $this->people->person(12);
        $guardianships = $this->app->make(Guardianships::class);
        $this->assertTrue($guardianships->add($guardian, $child));
        $this->assertTrue($guardianships->add($other, $child));
        $as = $this->callers->signedIn($guardian)['headers'];

        $read = $this->callOperation('GET', '/api/v1/people/'.$child->public_id, headers: $as)->assertStatus(200);

        $this->assertSame([$guardian->public_id], array_column((array) $read->json('guardians'), 'id'), 'The other guardian is left out.');
        $this->assertSame([$child->public_id, $child->display_name], [$read->json('id'), $read->json('displayName')]);
        $this->assertNotNull($read->json('email'), 'The rest of the record is answered.');
    }

    /**
     * A key given these permissions, made by an admin who holds them.
     *
     * @param  list<string>  $permissions  The permission keys.
     * @return array{id: string, key: string}
     */
    private function key(array $permissions): array
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::System, Area::Members, Area::Messages]), Permission::ReportsReportRunExportPersonalData]);

        return $this->makeKey($admin['headers'], $permissions, ['expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z')]);
    }

    /**
     * The real permission function with some people's fields hidden, bound for the rest of the test.
     */
    private function hiding(): HidingPermissionAnswer
    {
        $hiding = new HidingPermissionAnswer($this->app->make(PermissionFunction::class));
        $this->app->instance(PermissionAnswer::class, $hiding);
        $this->app->instance(VisibleClassesOfMany::class, $hiding);

        return $hiding;
    }

    /**
     * A person signed in, holding a role of exactly these permissions.
     *
     * @param  list<Permission>  $permissions  The role's permissions.
     * @param  bool  $live  Whether the role's powers are live in the session.
     * @param  ?Person  $person  Who signs in; a new person when null.
     * @return array<string, string> The headers that carry their token.
     */
    private function person(array $permissions, bool $live = true, ?Person $person = null): array
    {
        $person ??= $this->people->withSignIn();
        $this->grantPermissions($person, $permissions);

        return $this->callers->signedIn($person, null, $live)['headers'];
    }

    /**
     * Assert that a call about a person, with bad input and with good, is answered exactly as the same
     * call about an id that names nobody, leaves no row behind, and counts one refusal for each call.
     *
     * @param  string  $operation  The operation, for the messages.
     * @param  string  $method  The HTTP method.
     * @param  Person  $person  The person the caller may not be given.
     * @param  string  $tail  What follows the person's id in the path, with any query.
     * @param  ?array<string, mixed>  $body  The good body; null for none.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  Person  $caller  The person calling.
     */
    private function assertAnsweredAsForNobody(string $operation, string $method, Person $person, string $tail, ?array $body, array $as, Person $caller): void
    {
        $rows = $this->rowCounts();
        $subject = 'person:'.$caller->public_id;
        $before = $this->refusals($subject);
        $badTail = $method === 'GET' ? $tail.(str_contains($tail, '?') ? '&' : '?').'undeclared=1' : $tail;
        $badBody = $method === 'GET' ? null : ['undeclared' => true];

        $badInput = $this->callOperation($method, '/api/v1/people/'.$person->public_id.$badTail, $badBody, $as);
        $written = $this->callOperation($method, '/api/v1/people/'.$person->public_id.$tail, $body, $as);
        $afterHidden = $this->refusals($subject);
        $unknown = $this->callOperation($method, '/api/v1/people/'.$this->ids->next()->value.$badTail, $badBody, $as);

        $this->assertSame($unknown->assertStatus(403)->getContent(), $badInput->getContent(), "{$operation} answers bad input about a hidden person as for nobody.");
        $this->assertSame($unknown->getContent(), $written->getContent(), "{$operation} answers a call about a hidden person as for nobody.");
        $this->assertStringNotContainsString($person->display_name, (string) $written->getContent(), "{$operation} gives nothing of the hidden person.");
        $this->assertSame([$before + 2, $afterHidden + 1], [$afterHidden, $this->refusals($subject)], "{$operation} counts one refusal for each call, as an unknown id is counted.");
        $this->assertSame($rows, $this->rowCounts(), "{$operation} leaves no row, file, job, hook or kept answer.");
    }

    /**
     * How many rows the tables hold that a write about a person, or of the ledger, leaves behind.
     *
     * @return array<string, int> By table.
     */
    private function rowCounts(): array
    {
        $counts = [];
        foreach (['invoices', 'invoice_lines', 'invoice_adjustments', 'payments', 'credit_payout_orders', 'credit_payouts', 'guardianships', 'suspensions', 'sign_in_address_checks', 'sign_in_links', 'messages', 'hook_outbox', 'jobs', 'idempotency_keys', 'audit_entries', 'profile_field_values', 'stored_files', 'website_directory_listings', 'notification_preferences', 'text_consents', 'phone_confirmation_codes'] as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }

    /**
     * How many audit entries name a person as their record.
     *
     * @param  Person  $person  The person.
     */
    private function entriesAbout(Person $person): int
    {
        return DB::table('audit_entries')->where('record_type', 'person')->where('record_public_id', $person->public_id)->count();
    }

    /**
     * A person as stored now.
     *
     * @param  Person  $person  The person.
     */
    private function stored(Person $person): Person
    {
        $stored = $this->app->make(PersonRecords::class)->find($person->public_id);
        $this->assertInstanceOf(Person::class, $stored);

        return $stored;
    }

    /**
     * How many refusals of a permission are counted against a caller.
     *
     * @param  string  $subject  The caller as the log names it.
     */
    private function refusals(string $subject): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->where('subject', $subject)->sum('count');
    }
}
