<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Recovery\MethodRequest;
use App\Models\Recovery\RecoveryClosure;
use App\Services\Recovery\RecoveryNotices;
use App\Support\Notifications\NotificationTarget;

/**
 * The recovery tag's operations through the whole API layer (docs/design.md PAY-22, PAY-24, PAY-49,
 * SEC-10, SEC-32, SEC-62, R129, R178, R338): the payer reads their own case and another person's is not
 * found; the token of a case's link reads that case and that case's invoice and nothing else of the
 * payer; a person's cases are listed for them and not found for another; people are asked to save a
 * method once each, with a key, each a person the caller may be given, and their messages lead to the
 * portal and carry no link; the list of requests shows only people the caller may be given; an undeclared
 * field is refused; and no answer may be stored.
 */
final class RecoveryOperationsTest extends RecoveryTestCase
{
    public function test_a_payer_reads_their_own_case_as_declared_and_another_person_s_is_not_found(): void
    {
        [$payer, $own] = $this->signedIn();
        ['invoice' => $invoice, 'charge' => $charge, 'forId' => $forId] = $this->chargedInvoice($payer, 'tryAgainLater', amount: 1800);
        $case = $this->openCase($invoice, $charge);
        [, $other] = $this->signedIn();

        $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id, headers: $own)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('id', $case->public_id)->assertJsonPath('payer.id', $payer->public_id)->assertJsonPath('type', 'serviceTerm')
            ->assertJsonPath('forId', $forId)->assertJsonPath('cause', 'tryAgainLater')->assertJsonPath('standing', 'retrying')
            ->assertJsonPath('owed.amount', 1800)->assertJsonPath('lines.0.invoiceId', $invoice->public_id)->assertJsonPath('charges.0.chargeId', $charge->public_id)
            ->assertJsonPath('charges.0.failureReason', 'tryAgainLater')->assertJsonPath('held', false)->assertJsonPath('closedAt', null)
            ->assertJsonPath('nextRetryOn', $this->ledgerRows->day(3));
        $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id, headers: $other)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/recoveryCases/'.$this->unknownId()->value, headers: $own)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id.'?full=1', headers: $own)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
    }

    public function test_a_case_and_a_person_s_cases_answer_a_caller_who_may_not_name_the_payer_as_an_unknown_id(): void
    {
        $payer = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'neverWorks');
        $case = $this->openCase($invoice, $charge);
        [, $unnaming] = $this->signedIn([Permission::MoneyRecoveryView]);
        [, $naming] = $this->signedIn([Permission::MoneyRecoveryView, Permission::MembersPersonView]);

        foreach (['/recoveryCases/'.$case->public_id => '/recoveryCases/'.$this->unknownId()->value, '/people/'.$payer->public_id.'/recoveryCases' => '/people/'.$this->unknownId()->value.'/recoveryCases'] as $path => $unknownPath) {
            $hidden = $this->callOperation('GET', '/api/v1'.$path, headers: $unnaming);
            $unknown = $this->callOperation('GET', '/api/v1'.$unknownPath, headers: $unnaming);

            $this->assertSame($unknown->assertStatus(404)->getContent(), $hidden->getContent(), $path);
            $this->callOperation('GET', '/api/v1'.$path, headers: $naming)->assertStatus(200);
        }
    }

    public function test_an_admin_closes_an_open_case_with_a_reason_and_it_is_retried_and_told_no_more(): void
    {
        $payer = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'tryAgainLater');
        $case = $this->openCase($invoice, $charge);
        [$admin, $as] = $this->signedIn([Permission::MoneyRecoveryWork, Permission::MoneyRecoveryView, Permission::MembersPersonView]);
        $path = '/api/v1/recoveryCases/'.$case->public_id.'/closure';

        $closed = $this->callOperation('PUT', $path, ['reason' => 'Paid in cash at the front desk.'], $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('id', $case->public_id)->assertJsonPath('standing', 'ended');
        $this->assertNotNull($closed->json('closedAt'));
        $this->callOperation('PUT', $path, ['reason' => 'Again.'], $as)->assertStatus(200)->assertJsonPath('closedAt', $closed->json('closedAt'));
        $this->assertSame($admin->id, $this->stored(RecoveryClosure::class)->where('recovery_case_id', $case->id)->sole()->closed_by_person_id);
        $this->travel(3)->days();
        $this->runRetries();
        $this->runSteps();

        $this->assertCount(1, $this->chargesOf($case), 'A closed case is not retried.');
        $this->assertSame([], $this->sentTo(RecoveryNotices::PAYMENT_PROBLEM, $payer), 'A closed case sends no step.');
    }

    public function test_closing_a_recovered_case_is_refused_and_closing_refuses_a_member_an_unknown_case_and_an_undeclared_field(): void
    {
        [$payer, $own] = $this->signedIn();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'tryAgainLater');
        $case = $this->openCase($invoice, $charge);
        [, $as] = $this->signedIn([Permission::MoneyRecoveryWork, Permission::MembersPersonView]);
        [, $unnaming] = $this->signedIn([Permission::MoneyRecoveryWork]);
        $path = '/api/v1/recoveryCases/'.$case->public_id.'/closure';

        $this->callOperation('PUT', $path, ['reason' => 'Mine.'], $own)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $hidden = $this->callOperation('PUT', $path, ['reason' => 'Hidden.'], $unnaming)->assertStatus(404);
        $this->assertSame($this->callOperation('PUT', '/api/v1/recoveryCases/'.$this->unknownId()->value.'/closure', ['reason' => 'Hidden.'], $unnaming)->assertStatus(404)->getContent(), $hidden->getContent(), 'A payer the caller may not name is answered as an unknown case.');
        $this->callOperation('PUT', $path, ['reason' => 'Closed.', 'refund' => true], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('PUT', $path, ['reason' => ''], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->ledgerRows->pay($invoice);

        $this->callOperation('PUT', $path, ['reason' => 'Too late.'], $as)->assertStatus(409)->assertJsonPath('error.code', 'caseNotOpen');
        $this->assertSame(0, $this->stored(RecoveryClosure::class)->where('recovery_case_id', $case->id)->count());
    }

    public function test_a_case_s_link_reads_its_case_and_its_invoice_and_nothing_else_of_the_payer(): void
    {
        $payer = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'neverWorks');
        $case = $this->openCase($invoice, $charge);
        $otherInvoice = $this->ledgerRows->invoice($payer, [700], InvoiceLineType::ServiceTerm, forId: $this->unknownId()->value);
        $otherCase = $this->openCase($otherInvoice, null);
        $this->runSteps();
        $message = $this->messageAbout($case->public_id);
        $secret = substr($message->secrets['payLink'], strlen(self::FRONTEND.RecoveryNotices::LINK_PATH.'?'.RecoveryNotices::LINK_QUERY.'='));

        $exchanged = $this->callOperation('POST', '/api/v1/linkExchanges', ['secret' => $secret])->assertStatus(201)
            ->assertJsonPath('type', 'payOverdue')->assertJsonPath('recordId', $case->public_id);
        $token = ['Authorization' => 'Bearer '.$exchanged->json('token')];

        $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id, headers: $token)->assertStatus(200)
            ->assertJsonPath('id', $case->public_id)->assertJsonPath('payer.name', $payer->name)->assertJsonPath('owed.amount', 2500);
        $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, headers: $token)->assertStatus(200)->assertJsonPath('id', $invoice->public_id);
        $this->callOperation('GET', '/api/v1/invoices/'.$otherInvoice->public_id, headers: $token)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/recoveryCases/'.$otherCase->public_id, headers: $token)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/recoveryCases', headers: $token)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->ledgerRows->pay($invoice);
        $this->callOperation('POST', '/api/v1/linkExchanges', ['secret' => $secret])->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');
    }

    public function test_a_person_s_cases_are_listed_for_them_and_not_found_for_another(): void
    {
        [$payer, $own] = $this->signedIn();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'neverWorks');
        $case = $this->openCase($invoice, $charge);
        [, $other] = $this->signedIn();

        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/recoveryCases', headers: $own)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('items.0.id', $case->public_id)->assertJsonPath('items.0.standing', 'waitingOnMember')->assertJsonPath('nextCursor', null);
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/recoveryCases', headers: $other)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value.'/recoveryCases', headers: $own)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/recoveryCases?open=1', headers: $own)->assertStatus(400);
    }

    public function test_people_are_asked_to_save_a_method_once_each_and_their_messages_carry_a_link_that_saves_one(): void
    {
        [, $admin] = $this->signedIn([Permission::MoneyRecoveryManage, Permission::MoneyRecoveryList, Permission::MembersPersonView, Permission::MoneyPaymentView]);
        $first = $this->people->person();
        $second = $this->people->person();
        $body = ['reason' => 'pluginClosing', 'personIds' => [$first->public_id, $second->public_id]];
        $key = ['Idempotency-Key' => 'ask-'.$this->unknownId()->value];

        $response = $this->callOperation('POST', '/api/v1/methodRequests', $body, [...$admin, ...$key])->assertStatus(202)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('requests.0.person.id', $first->public_id)->assertJsonPath('requests.1.person.id', $second->public_id)
            ->assertJsonPath('requests.0.reason', 'pluginClosing')->assertJsonPath('requests.0.savedAt', null);
        $this->callOperation('POST', '/api/v1/methodRequests', $body, [...$admin, ...$key])->assertStatus(202)->assertJsonPath('requests.0.id', $response->json('requests.0.id'));
        $this->callOperation('POST', '/api/v1/methodRequests', $body, $admin)->assertStatus(202)->assertJsonPath('requests.1.id', $response->json('requests.1.id'));
        $this->assertSame(1, $this->stored(MethodRequest::class)->where('person_id', $first->id)->count(), 'A person asked already for the same reason is not asked again.');

        $this->runSteps();
        $sent = $this->sentTo(RecoveryNotices::METHOD_REQUESTED, $first);
        $this->assertNotSame([], $sent);
        $this->assertStringStartsWith(self::FRONTEND.RecoveryNotices::SAVE_LINK_PATH.'?link=', $sent[0]->secrets['address'] ?? '', 'A person who holds no method is sent a link that saves one, as a secret.');
        $this->assertArrayNotHasKey('address', $sent[0]->parameters);
        $this->savedFake($first, $this->plugin);
        $this->travel(3)->days();
        $this->runSteps();

        $this->assertCount(count($sent), $this->sentTo(RecoveryNotices::METHOD_REQUESTED, $first), 'A person who saved a method is not asked again.');
        $this->assertGreaterThan(count($sent), count($this->sentTo(RecoveryNotices::METHOD_REQUESTED, $second)));
        [, $later] = $this->signedIn([Permission::MoneyRecoveryList, Permission::MembersPersonView, Permission::MoneyPaymentView]);
        $listed = $this->callOperation('GET', '/api/v1/methodRequests?limit=200', headers: $later)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $byPerson = [];
        foreach ((array) $listed->json('items') as $item) {
            $this->assertIsArray($item);
            $byPerson[(string) data_get($item, 'person.id')] = data_get($item, 'savedAt');
        }
        $this->assertNotNull($byPerson[$first->public_id] ?? null);
        $this->assertArrayHasKey($second->public_id, $byPerson);
        $this->assertNull($byPerson[$second->public_id]);
    }

    public function test_asking_refuses_a_person_not_on_file_an_undeclared_field_and_a_call_with_no_key(): void
    {
        [, $admin] = $this->signedIn([Permission::MoneyRecoveryManage, Permission::MembersPersonView, Permission::MoneyPaymentView]);
        $person = $this->people->person();

        $this->callOperation('POST', '/api/v1/methodRequests', ['reason' => 'cardNotTakenOver', 'personIds' => [$person->public_id, $this->unknownId()->value]], $admin)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', '/api/v1/methodRequests', ['reason' => 'cardNotTakenOver', 'personIds' => [$person->public_id], 'note' => 'x'], $admin)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->freshKeyForEachWrite = false;
        $this->callOperation('POST', '/api/v1/methodRequests', ['reason' => 'cardNotTakenOver', 'personIds' => [$person->public_id]], $admin)
            ->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        [, $unseeing] = $this->signedIn([Permission::MoneyRecoveryManage]);
        $this->freshKeyForEachWrite = true;
        $this->callOperation('POST', '/api/v1/methodRequests', ['reason' => 'cardNotTakenOver', 'personIds' => [$person->public_id]], $unseeing)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');

        $this->assertSame(0, $this->stored(MethodRequest::class)->where('person_id', $person->id)->count());
    }

    public function test_the_list_of_requests_shows_only_people_the_caller_may_be_given(): void
    {
        [, $admin] = $this->signedIn([Permission::MoneyRecoveryManage, Permission::MembersPersonView, Permission::MoneyPaymentView]);
        $person = $this->people->person();
        $this->callOperation('POST', '/api/v1/methodRequests', ['reason' => 'legacySubscriber', 'personIds' => [$person->public_id]], $admin)->assertStatus(202);
        [, $unseeing] = $this->signedIn([Permission::MoneyRecoveryList]);

        $listed = $this->callOperation('GET', '/api/v1/methodRequests?limit=200', headers: $unseeing)->assertStatus(200);

        $this->assertNotContains($person->public_id, array_map(static fn (mixed $item): mixed => data_get($item, 'person.id'), (array) $listed->json('items')));
    }

    /**
     * The first message handed over about a case.
     *
     * @param  string  $caseId  The case's public id.
     */
    private function messageAbout(string $caseId): NotificationTarget
    {
        foreach ($this->notifier->sent as $sent) {
            if (($sent['target']->parameters['caseId'] ?? null) === $caseId && isset($sent['target']->secrets['payLink'])) {
                return $sent['target'];
            }
        }
        $this->fail('No message about the case was handed over.');
    }
}
