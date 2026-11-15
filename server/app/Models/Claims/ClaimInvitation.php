<?php

declare(strict_types=1);

namespace App\Models\Claims;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Claims\ClaimHeldBack;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\SignInPages\SignInLink;
use App\Services\Claims\ClaimInvitations;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An invitation to claim a record the move brought (docs/design.md MIG-4, W-72): one sending of the
 * claim's link to one person. It is made by an admin's act, alone or in a run, and the worker then
 * records the link it sent, or why it held the invitation back. Written only through
 * {@see ClaimInvitations}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id Whom it invites.
 * @property ?int $sign_in_link_id The link the worker sent; null until it has, and where it held it back.
 * @property ?ClaimHeldBack $held_back Why the worker held it back; null where it sent the link or has not run.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('claim_invitations')]
#[Fillable(['person_id', 'sign_in_link_id', 'held_back'])]
final class ClaimInvitation extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: an invitation names its person and its link, and nothing of the link's secret.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'sign_in_link_id' => AuditClass::Ordinary,
            'held_back' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the person invited and the link sent.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'person_id' => AuditReference::toRecord(Person::class),
            'sign_in_link_id' => AuditReference::toRecord(SignInLink::class),
        ];
    }

    /**
     * The row key of the person it invites.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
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
            'person_id' => 'integer',
            'sign_in_link_id' => 'integer',
            'held_back' => ClaimHeldBack::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
