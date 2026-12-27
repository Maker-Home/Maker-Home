<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Contracts\Capabilities\PaymentReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentReportType;
use App\Models\PaymentReports\Dispute;
use App\Models\PaymentReports\DisputeNote;
use App\Models\People\Person;
use App\Support\Memberships\Money;

/** listDisputes, readDispute and addDisputeNote through the whole API layer (PAY-11, SEC-10, API-4). */
final class DisputeOperationsTest extends PaymentReportsTestCase
{
    public function test_an_admin_lists_and_reads_disputes_and_notes_one_once_for_one_key(): void
    {
        [$open, $payer] = $this->dispute();
        [$decided] = $this->dispute(PaymentDisputeState::Lost);
        [$admin, $as] = $this->disputeAdmin();

        $all = (array) $this->callOperation('GET', '/api/v1/disputes', headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->json('items');
        $ids = array_map(static fn (array $item): mixed => $item['id'], $all);
        $this->assertContains($open->public_id, $ids);
        $this->assertContains($decided->public_id, $ids);
        $openIds = array_map(static fn (array $item): mixed => $item['id'], (array) $this->callOperation('GET', '/api/v1/disputes?open=true', headers: $as)->assertStatus(200)->json('items'));
        $this->assertContains($open->public_id, $openIds);
        $this->assertNotContains($decided->public_id, $openIds);
        $this->callOperation('GET', '/api/v1/disputes?undeclared=1', headers: $as)->assertStatus(400);

        $this->callOperation('GET', '/api/v1/disputes/'.$open->public_id.'?include=notes', headers: $as)->assertStatus(200)
            ->assertJsonPath('state', 'opened')->assertJsonPath('payer', ['id' => $payer->public_id, 'name' => 'Refund Payer'])
            ->assertJsonPath('events.0.state', 'opened')->assertJsonPath('events.0.amount.amount', 1800)->assertJsonPath('included.notes.items', []);

        $headers = [...$as, ...$this->key()];
        $body = ['words' => 'Sent the sign-in sheet to the payment company.'];
        $this->callOperationFromRead('POST', '/api/v1/disputes/'.$open->public_id.'/notes', $body, $headers)->assertStatus(201)
            ->assertJsonPath('words', $body['words'])->assertJsonPath('writtenByPersonId', $admin->public_id);
        $this->callOperationFromRead('POST', '/api/v1/disputes/'.$open->public_id.'/notes', $body, $headers)->assertStatus(201);
        $this->assertSame(1, $this->stored(DisputeNote::class)->where('dispute_id', $open->id)->count(), 'A second press writes no second note.');
    }

    public function test_the_notes_are_listed_oldest_first_a_page_at_a_time_and_refused_to_a_caller_not_shown_the_payers_admin_class(): void
    {
        [$dispute] = $this->dispute();
        [, $as] = $this->disputeAdmin();
        [, $blind] = $this->blindTo(VisibilityClass::Admin);
        $path = '/api/v1/disputes/'.$dispute->public_id.'/notes';
        foreach (['Called the payment company.', 'Sent the door log.'] as $words) {
            $this->callOperationFromRead('POST', $path, ['words' => $words], [...$as, ...$this->key()])->assertStatus(201);
        }

        $first = $this->callOperation('GET', $path.'?limit=1', headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->assertSame(['Called the payment company.'], array_column((array) $first->json('items'), 'words'));
        $next = $this->callOperation('GET', $path.'?limit=1&cursor='.urlencode((string) $first->json('nextCursor')), headers: $as)->assertStatus(200);
        $this->assertSame(['Sent the door log.'], array_column((array) $next->json('items'), 'words'), 'The oldest first.');
        $this->assertNull($next->json('nextCursor'));
        $read = $this->callOperation('GET', '/api/v1/disputes/'.$dispute->public_id.'?include=notes', headers: $as)->assertStatus(200);
        $this->assertSame(['Called the payment company.', 'Sent the door log.'], array_column((array) $read->json('included.notes.items'), 'words'), 'The read gives the first page.');

        $this->callOperation('GET', $path, headers: $blind)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame([], $this->callOperation('GET', '/api/v1/disputes/'.$dispute->public_id.'?include=notes', headers: $blind)->json('includable') ?? [], 'Nor is the include offered.');
    }

    public function test_a_member_an_undeclared_field_and_a_missing_key_are_refused(): void
    {
        [$dispute, $payer] = $this->dispute();
        [, $own] = $this->signedIn(person: $payer);
        [, $as] = $this->disputeAdmin();

        $this->callOperation('GET', '/api/v1/disputes', headers: $own)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/disputes/'.$dispute->public_id, headers: $own)->assertStatus(403)->assertJsonPath('error.permission', 'money.dispute.view');
        $this->callOperationFromRead('POST', '/api/v1/disputes/'.$dispute->public_id.'/notes', ['words' => 'Mine.'], [...$own, ...$this->key()])->assertStatus(403);
        $this->callOperationFromRead('POST', '/api/v1/disputes/'.$dispute->public_id.'/notes', ['words' => 'A note.', 'status' => 'won'], [...$as, ...$this->key()])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->freshKeyForEachWrite = false;
        $this->callOperationFromRead('POST', '/api/v1/disputes/'.$dispute->public_id.'/notes', ['words' => 'A note.'], $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');

        $this->assertSame(0, $this->stored(DisputeNote::class)->where('dispute_id', $dispute->id)->count());
    }

    public function test_a_list_is_given_to_one_who_sees_every_payers_money_and_a_payer_whose_money_is_hidden_is_refused_as_an_unknown_id_is(): void
    {
        [, $noNames] = $this->signedIn([Permission::MoneyDisputeView, Permission::MoneyDisputeEdit, Permission::MoneyAccountView]);
        $this->callOperation('GET', '/api/v1/disputes', headers: $noNames)->assertStatus(200);

        foreach ([VisibilityClass::Money] as $class) {
            [$dispute, $payer] = $this->dispute();
            [, $as] = $this->blindTo($class);

            $read = $this->callOperation('GET', '/api/v1/disputes/'.$dispute->public_id, headers: $as);
            $unknownRead = $this->callOperation('GET', '/api/v1/disputes/'.$this->unknownId()->value, headers: $as);
            $note = $this->callOperationFromRead('POST', '/api/v1/disputes/'.$dispute->public_id.'/notes', ['words' => 'Hidden.'], [...$as, ...$this->key()]);
            $unknownNote = $this->callOperationFromRead('POST', '/api/v1/disputes/'.$this->unknownId()->value.'/notes', ['words' => 'Hidden.'], [...$as, ...$this->key()]);

            $read->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', $class->getVisibilityPermission()->value);
            $this->assertSame($read->getContent(), $unknownRead->getContent(), $class->value);
            $note->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', $class->getVisibilityPermission()->value);
            $this->assertSame($note->getContent(), $unknownNote->getContent(), $class->value);
            $this->assertSame(0, $this->stored(DisputeNote::class)->where('dispute_id', $dispute->id)->count());
        }
    }

    /**
     * A dispute of a payment a fake plugin took, as its company reported it.
     *
     * @param  PaymentDisputeState  $status  Where it stands.
     * @return array{0: Dispute, 1: Person}
     */
    private function dispute(PaymentDisputeState $status = PaymentDisputeState::Opened): array
    {
        $paid = $this->paid([1800]);
        $reference = 'fake-dp-'.bin2hex(random_bytes(6));
        $this->report($paid['plugin'], new PaymentReport(PaymentReportType::Dispute, $reference, new \DateTimeImmutable('-1 hour'), chargeProviderReference: $paid['charge']->provider_reference, amount: new Money(1800, self::CURRENCY), disputeStatus: $status));

        return [$this->stored(Dispute::class)->where('provider_reference', $reference)->sole(), $paid['payer']];
    }

    /**
     * An admin who may read and note disputes and be given every payer, and the admins named beside one.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function disputeAdmin(): array
    {
        return $this->signedIn([Permission::MoneyDisputeView, Permission::MoneyDisputeEdit, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
    }

    /**
     * A caller who holds what a dispute admin holds but the permission that shows a class of the payer's details.
     *
     * @param  VisibilityClass  $class  The class the caller may not see.
     * @return array{0: Person, 1: array<string, string>}
     */
    private function blindTo(VisibilityClass $class): array
    {
        return $this->signedIn(array_values(array_filter([Permission::MoneyDisputeView, Permission::MoneyDisputeEdit, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView], static fn (Permission $granted): bool => $granted !== $class->getVisibilityPermission())));
    }
}
