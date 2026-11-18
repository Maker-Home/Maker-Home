<?php

declare(strict_types=1);

namespace App\Models\Agreements;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\People\WritesMoments;
use App\Services\Agreements\AgreementBook;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One numbered version of an agreement, with its exact text, the moment it took effect, and the day by
 * which everyone must sign it again where its publisher required that (docs/design.md AGR-1, AGR-3). It is never edited once published: a change of wording is a new version, and the newest is the
 * current one. Written only through {@see AgreementBook}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $agreement_id
 * @property int $number From 1, one more than the version before.
 * @property string $text The exact text, as signed.
 * @property CarbonImmutable $takes_effect_at
 * @property ?string $sign_again_by `Y-m-d`: the day by which everyone who signed an earlier version must sign
 *                                  this one, where its publisher chose to require everyone to sign again;
 *                                  null where earlier signatures still count, and always on version 1.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('agreement_versions')]
#[Fillable(['agreement_id', 'number', 'text', 'takes_effect_at', 'sign_again_by'])]
final class AgreementVersion extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of a version is a person's.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'agreement_id' => AuditClass::Ordinary,
            'number' => AuditClass::Ordinary,
            'text' => AuditClass::Ordinary,
            'takes_effect_at' => AuditClass::Ordinary,
            'sign_again_by' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['agreement_id' => AuditReference::toRecord(Agreement::class)];
    }

    /**
     * A version names no person, so a merge moves nothing of it.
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
            'agreement_id' => 'integer',
            'number' => 'integer',
            'takes_effect_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
