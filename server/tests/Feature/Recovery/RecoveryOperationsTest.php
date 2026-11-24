<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Recovery\RecoveryClosure;
use App\Services\Recovery\RecoveryNotices;
use App\Support\Notifications\NotificationTarget;

/**
 * The recovery tag's operations through the whole API layer (docs/design.md PAY-22, PAY-24, SEC-10,
 * SEC-32, SEC-62, R129, R178, R338): the payer reads their own case and another person's is not found;
 * the token of a case's link reads that case and that case's invoice and nothing else of the payer; a
 * person's cases are listed for them and not found for another; an undeclared field is refused; and no
 * answer may be stored.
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
            ->assertJsonPath('id', $case->public_id)->assertJsonPath('payer.id', $payer->public_id)->assertJsonPath('type', 'itemTerm')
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
        [, $unnaming] = $this->signedIn([Permission::MoneyRecoveryCaseView]);
        [, $naming] = $this->signedIn([Permission::MoneyRecoveryCaseView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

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
        [$admin, $as] = $this->signedIn([Permission::MoneyGraceExtensionDelete, Permission::MoneyGraceExtensionEdit, Permission::MoneyRecoveryCaseClose, Permission::MoneyRecoveryCaseEdit, Permission::MoneyRecoveryCaseHold, Permission::MoneyRecoveryCaseRelease, Permission::MoneyRecoveryCaseSendReminder, Permission::MoneyRecoveryCaseView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $path = '/api/v1/recoveryCases/'.$case->public_id.'/close';

        $closed = $this->callOperationFromRead('PUT', $path, ['reason' => 'Paid in cash at the front desk.'], $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('id', $case->public_id)->assertJsonPath('standing', 'ended');
        $this->assertNotNull($closed->json('closedAt'));
        $this->callOperationFromRead('PUT', $path, ['reason' => 'Again.'], $as)->assertStatus(200)->assertJsonPath('closedAt', $closed->json('closedAt'));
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
        [, $as] = $this->signedIn([Permission::MoneyGraceExtensionDelete, Permission::MoneyGraceExtensionEdit, Permission::MoneyRecoveryCaseClose, Permission::MoneyRecoveryCaseEdit, Permission::MoneyRecoveryCaseHold, Permission::MoneyRecoveryCaseRelease, Permission::MoneyRecoveryCaseSendReminder, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [, $unnaming] = $this->signedIn([Permission::MoneyGraceExtensionDelete, Permission::MoneyGraceExtensionEdit, Permission::MoneyRecoveryCaseClose, Permission::MoneyRecoveryCaseEdit, Permission::MoneyRecoveryCaseHold, Permission::MoneyRecoveryCaseRelease, Permission::MoneyRecoveryCaseSendReminder]);
        $path = '/api/v1/recoveryCases/'.$case->public_id.'/close';

        $this->callOperationFromRead('PUT', $path, ['reason' => 'Mine.'], $own)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $hidden = $this->callOperationFromRead('PUT', $path, ['reason' => 'Hidden.'], $unnaming)->assertStatus(404);
        $this->assertSame($this->callOperationFromRead('POST', '/api/v1/recoveryCases/'.$this->unknownId()->value.'/close', ['reason' => 'Hidden.'], $unnaming)->assertStatus(404)->getContent(), $hidden->getContent(), 'A payer the caller may not name is answered as an unknown case.');
        $this->callOperationFromRead('PUT', $path, ['reason' => 'Closed.', 'refund' => true], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationFromRead('PUT', $path, ['reason' => ''], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->ledgerRows->pay($invoice);

        $this->callOperationFromRead('PUT', $path, ['reason' => 'Too late.'], $as)->assertStatus(409)->assertJsonPath('error.code', 'caseNotOpen');
        $this->assertSame(0, $this->stored(RecoveryClosure::class)->where('recovery_case_id', $case->id)->count());
    }

    public function test_a_case_s_link_reads_its_case_and_its_invoice_and_nothing_else_of_the_payer(): void
    {
        $payer = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'neverWorks');
        $case = $this->openCase($invoice, $charge);
        $otherInvoice = $this->ledgerRows->invoice($payer, [700], InvoiceLineType::ItemTerm, forId: $this->unknownId()->value);
        $otherCase = $this->openCase($otherInvoice, null);
        $this->runSteps();
        $message = $this->messageAbout($case->public_id);
        $secret = substr($message->secrets['payLink'], strlen(self::FRONTEND.RecoveryNotices::LINK_PATH.'?'.RecoveryNotices::LINK_QUERY.'='));

        $exchanged = $this->callOperation('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(201)
            ->assertJsonPath('type', 'payOverdue')->assertJsonPath('recordId', $case->public_id);
        $token = ['Authorization' => 'Bearer '.$exchanged->json('token')];

        $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id, headers: $token)->assertStatus(200)
            ->assertJsonPath('id', $case->public_id)->assertJsonPath('payer.name', $payer->display_name)->assertJsonPath('owed.amount', 2500);
        $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, headers: $token)->assertStatus(200)->assertJsonPath('id', $invoice->public_id);
        $this->callOperation('GET', '/api/v1/invoices/'.$otherInvoice->public_id, headers: $token)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/recoveryCases/'.$otherCase->public_id, headers: $token)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/recoveryCases', headers: $token)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->ledgerRows->pay($invoice);
        $this->callOperation('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');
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
