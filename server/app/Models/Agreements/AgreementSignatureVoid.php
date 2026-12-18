<?php

declare(strict_types=1);

namespace App\Models\Agreements;

use App\Contracts\AuditedRecord;
use App\Enums\Agreements\AgreementSignatureVoidReason;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\People\WritesMoments;
use App\Services\Agreements\AgreementReferenceHolder;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A signature that no longer counts (docs/design.md AGR-2, MEM-14, D214): the signature and why. The
 * signature stays as it was written and is still shown, as not counted; whether a person is current is
 * worked out from their signatures without it. Written only by a merge ({@see AgreementReferenceHolder}),
 * at most once for a signature, and never changed or removed.
 *
 * @property int $id
 * @property string $public_id
 * @property int $agreement_signature_id
 * @property AgreementSignatureVoidReason $reason
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('agreement_signature_voids')]
#[Fillable(['agreement_signature_id', 'reason'])]
final class AgreementSignatureVoid extends Model implements AuditedRecord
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
        return [
            'public_id' => AuditClass::Ordinary,
            'agreement_signature_id' => AuditClass::Ordinary,
            'reason' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the signature.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'agreement_signature_id' => AuditReference::toRecord(AgreementSignature::class),
        ];
    }

    /**
     * The trail names a void of a signature through its signature (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'agreement_signature_id';
    }

    /**
     * None of its columns names a person, so a merge moves nothing of it.
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return [];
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
            'agreement_signature_id' => 'integer',
            'reason' => AgreementSignatureVoidReason::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
