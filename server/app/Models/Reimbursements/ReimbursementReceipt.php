<?php

declare(strict_types=1);

namespace App\Models\Reimbursements;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\People\WritesMoments;
use App\Services\Reimbursements\ReimbursementReceipts;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A picture of the receipt of a reimbursement request (docs/design.md PAY-74, SEC-17): the record the picture
 * belongs to, kept encrypted through the stored files under the purpose {@see ReimbursementReceipts::PURPOSE}.
 * A request has one to three, in the order they were sent. Kept as written: a receipt is evidence of what was
 * paid back, so it and its file are never changed or removed. It is read only with its request, by whoever may
 * read the request: it belongs to the request's person, as the request does (PRM-15).
 *
 * @property int $id
 * @property string $public_id
 * @property int $reimbursement_request_id Whose receipt it is.
 * @property int $position Its place among the request's receipts, from nought.
 * @property int $width Its width in pixels, as its header gave it.
 * @property int $height Its height in pixels, as its header gave it.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read ?ReimbursementRequest $request
 */
#[Table('reimbursement_receipts')]
#[Fillable(['reimbursement_request_id', 'position', 'width', 'height'])]
final class ReimbursementReceipt extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'reimbursement_request_id', 'position', 'width', 'height'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }

        return $classes;
    }

    /**
     * What each reference column refers to.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['reimbursement_request_id' => AuditReference::toRecord(ReimbursementRequest::class)];
    }

    /**
     * The trail names a receipt through its request (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'reimbursement_request_id';
    }

    /**
     * None: a receipt names no person.
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return [];
    }

    /**
     * The request it is a picture of.
     *
     * @return BelongsTo<ReimbursementRequest, $this>
     */
    public function request(): BelongsTo
    {
        return $this->belongsTo(ReimbursementRequest::class, 'reimbursement_request_id');
    }

    /**
     * The row key of the person it belongs to: the person who asked for the request it is a picture of.
     */
    #[\Override]
    public function personKey(): int
    {
        $request = $this->request;
        if (! $request instanceof ReimbursementRequest) {
            throw new \LogicException('A receipt\'s request is never removed.');
        }

        return $request->person_id;
    }

    /**
     * The columns' PHP types.
     *
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'reimbursement_request_id' => 'integer',
            'position' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
