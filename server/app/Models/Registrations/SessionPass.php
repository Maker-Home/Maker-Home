<?php

declare(strict_types=1);

namespace App\Models\Registrations;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Registrations\SessionPasses;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A session pass issued for one registration (docs/design.md EVT-33, SEC-36, D303): the fingerprint of its
 * text, when it was issued and, once a new pass was sent in its place, when it was replaced. Its text is
 * kept nowhere: the fingerprint is a secret to the audit trail, which records that it was set and never
 * its value (AUD-9). A replaced pass is never brought back. Whether it lets anyone in follows its
 * registration and is never stored (EVT-35). Written only through {@see SessionPasses}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $registration_id The registration it is for.
 * @property string $fingerprint The SHA-256 of its whole text, in hexadecimal.
 * @property CarbonImmutable $issued_at When it was made, in the worker that sent it.
 * @property ?CarbonImmutable $replaced_at When a new pass was sent in its place; null while it works.
 * @property CarbonImmutable $updated_at
 */
#[Table('session_passes')]
#[Fillable(['registration_id', 'fingerprint', 'replaced_at'])]
final class SessionPass extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The moment a pass is made is the moment it is issued. */
    public const string CREATED_AT = 'issued_at';

    /**
     * Each column's audit class: the fingerprint is a secret, and the rest is ordinary.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'registration_id' => AuditClass::Ordinary,
            'fingerprint' => AuditClass::Secret,
            'issued_at' => AuditClass::Ordinary,
            'replaced_at' => AuditClass::Ordinary,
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
        return [
            'registration_id' => AuditReference::toRecord(Registration::class),
        ];
    }

    /**
     * The trail names a session pass through its registration (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'registration_id';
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
            'registration_id' => 'integer',
            'issued_at' => 'immutable_datetime',
            'replaced_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
