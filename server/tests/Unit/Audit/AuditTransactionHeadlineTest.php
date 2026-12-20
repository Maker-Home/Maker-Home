<?php

declare(strict_types=1);

namespace Tests\Unit\Audit;

use App\Enums\ActorType;
use App\Enums\AddressVoucher;
use App\Enums\AuditEntryType;
use App\Enums\CredentialType;
use App\Http\Resources\Audit\AuditActor;
use App\Http\Resources\Audit\AuditCredential;
use App\Http\Resources\Audit\AuditEntry;
use App\Http\Resources\Audit\AuditOrigin;
use App\Http\Resources\Audit\AuditRecord;
use App\Http\Resources\Audit\AuditRecordParent;
use App\Http\Resources\Audit\AuditTransaction;
use App\Support\PublicId;
use PHPUnit\Framework\TestCase;

/**
 * The record a transaction is read by (docs/design.md AUD-7): the first of its records that belongs to no
 * other record of it, so an act that writes a child and then updates its parent is read by the parent.
 */
final class AuditTransactionHeadlineTest extends TestCase
{
    public function test_a_child_written_before_its_parents_update_does_not_name_the_row(): void
    {
        $allocation = $this->entry('Alloc001', 'paymentAllocation', new AuditRecordParent('invoice', $this->id('Invoic01'), 'Invoice 1'));
        $invoice = $this->entry('Invoic01', 'invoice', null);
        $lone = $this->entry('Line0001', 'invoiceLine', new AuditRecordParent('invoice', $this->id('Elsewhe1'), 'Invoice 2'));

        $read = AuditTransaction::of('tx', [$allocation, $invoice], 2);
        $childOfAbsent = AuditTransaction::of('tx', [$lone, $invoice], 2);

        $this->assertSame('invoice', $read->record->type, 'The parent names the row.');
        $this->assertSame('invoiceLine', $childOfAbsent->record->type, 'A record whose parent is not in the row may name it.');
    }

    /**
     * An entry of one record.
     *
     * @param  string  $id  The record's id.
     * @param  string  $type  The record's type.
     * @param  ?AuditRecordParent  $parent  The record it belongs to.
     */
    private function entry(string $id, string $type, ?AuditRecordParent $parent): AuditEntry
    {
        return new AuditEntry(
            $this->id('Entry'.substr($id, -3)),
            new \DateTimeImmutable('2030-01-01T00:00:00Z'),
            AuditEntryType::Change,
            new AuditActor(ActorType::System, null, null, null, 'scheduledJob:sample'),
            new AuditCredential(CredentialType::None, [], null),
            null,
            new AuditRecord($type, $this->id($id), null, $parent),
            [],
            new AuditOrigin(null, null, AddressVoucher::None, null),
            null,
            'tx',
        );
    }

    /**
     * A public id from its text.
     *
     * @param  string  $text  The id.
     */
    private function id(string $text): PublicId
    {
        $id = PublicId::fromText($text);
        $this->assertInstanceOf(PublicId::class, $id);

        return $id;
    }
}
