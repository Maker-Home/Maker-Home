<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Audit\ListAuditTransactionsRequest;
use Illuminate\Support\Facades\DB;

/**
 * A certification gained is one act on the trail (docs/design.md AUD-1, AUD-7, CERT-3): the holding and
 * its grant are written in one transaction, so listAuditTransactions answers them as one transaction of
 * two entries, the holding first, and a filter on the grant's record finds that transaction whole, the
 * grant first, still read by the holding.
 */
final class CertificationGainedTransactionTest extends CertificationsTestCase
{
    public function test_a_certification_gained_is_one_transaction_of_the_holding_and_its_grant(): void
    {
        $keeper = $this->keeper();
        $this->grantPermissions($keeper['person'], [Permission::SystemAuditEntryView]);
        $person = $this->people->person();
        $holdingId = (string) $this->grant($keeper['headers'], $person, $this->certification($keeper['headers']))->assertStatus(200)->json('id');
        $grantId = (string) DB::table('audit_entries')->where('record_type', 'certificationGrant')
            ->whereRaw('changes @> ?::jsonb', [json_encode([['field' => 'certificationHoldingId', 'after' => $holdingId]], JSON_THROW_ON_ERROR)])->value('record_public_id');

        $byHolding = $this->transactions('recordType=certificationHolding&recordId='.$holdingId, $keeper['headers']);
        $byGrant = $this->transactions('recordType=certificationGrant&recordId='.$grantId, $keeper['headers']);

        $this->assertCount(1, $byHolding);
        $gained = $byHolding[0];
        $this->assertSame(2, $gained['entryCount']);
        $this->assertSame(['certificationHolding '.$holdingId, 'certificationGrant '.$grantId], array_map(static fn (array $entry): string => $entry['record']['type'].' '.$entry['record']['id'], $gained['entries']));
        $this->assertSame(['certificationHolding', $holdingId], [$gained['record']['type'], $gained['record']['id']], 'The first record is the holding.');
        $this->assertSame('grantCertification', $gained['operationId']);
        $this->assertCount(1, $byGrant);
        $this->assertSame($gained['id'], $byGrant[0]['id'], 'The grant\'s record finds the same transaction.');
        $this->assertSame(['certificationGrant '.$grantId, 'certificationHolding '.$holdingId], array_map(static fn (array $entry): string => $entry['record']['type'].' '.$entry['record']['id'], $byGrant[0]['entries']), 'Whole, the entry asked for first.');
        $this->assertSame(['certificationHolding', $holdingId], [$byGrant[0]['record']['type'], $byGrant[0]['record']['id']], 'The row is still read by the holding, the grant\'s parent.');
    }

    /**
     * The transactions a query finds, through the operation.
     *
     * @param  string  $query  The query, without its question mark.
     * @param  array<string, string>  $as  Who reads.
     * @return list<array{id: string, entryCount: int, operationId: ?string, record: array{type: string, id: string}, entries: list<array{record: array{type: string, id: string}}>}>
     */
    private function transactions(string $query, array $as): array
    {
        $response = $this->callOperation('GET', '/api/v1/auditTransactions?'.$query, headers: $as)->assertStatus(200);
        $this->app->forgetInstance(ListAuditTransactionsRequest::class);
        /** @var list<array{id: string, entryCount: int, operationId: ?string, record: array{type: string, id: string}, entries: list<array{record: array{type: string, id: string}}>}> $items */
        $items = (array) $response->json('items');

        return $items;
    }
}
