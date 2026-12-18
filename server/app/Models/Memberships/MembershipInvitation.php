<?php

declare(strict_types=1);

namespace App\Models\Memberships;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Memberships\MembershipInvitationState;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Memberships\MembershipInvitations;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An adult invited to take a place on a plan that covers more than one person (docs/design.md MEM-2, D271):
 * the legal name, the address and the age band the payer gave, who invited them, when it runs out, and when it was
 * accepted, declined or canceled, with the person who took the place, and the membership of their own that
 * the accept ended, where it ended one. It holds a place on the plan while it
 * waits. Whether it waits, was answered or ran out is worked out from those moments when asked, never stored
 * (P6). Written only through {@see MembershipInvitations}.
 *
 * It belongs to the person its membership belongs to now, the payer, whose relationship to a caller the
 * permission function reads (PRM-15); the link sent to the address reaches it as its subject alone.
 *
 * @property int $id
 * @property string $public_id
 * @property int $membership_id
 * @property string $legal_name The legal name the payer gave, one line.
 * @property string $email The address it was sent to.
 * @property int $age_band The age the band starts at that the person was invited as.
 * @property ?int $invited_by_person_id Who invited them: the payer, or an admin acting for them; null where an integration key invited them.
 * @property ?int $invited_by_integration_key_id The integration key that invited them, where a key called alone; null otherwise.
 * @property CarbonImmutable $expires_at When it runs out unanswered.
 * @property ?CarbonImmutable $accepted_at
 * @property ?CarbonImmutable $declined_at
 * @property ?CarbonImmutable $canceled_at
 * @property ?int $person_id The person who took the place, once it was accepted.
 * @property ?int $ended_membership_id The membership of their own that the person's accept ended; null where it ended none.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('membership_invitations')]
#[Fillable(['membership_id', 'legal_name', 'email', 'age_band', 'invited_by_person_id', 'invited_by_integration_key_id', 'expires_at', 'accepted_at', 'declined_at', 'canceled_at', 'person_id', 'ended_membership_id'])]
final class MembershipInvitation extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the legal name and the address a payer typed are sensitive.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'membership_id', 'age_band', 'invited_by_person_id', 'invited_by_integration_key_id', 'expires_at', 'accepted_at', 'declined_at', 'canceled_at', 'person_id', 'ended_membership_id'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }
        foreach (['legal_name', 'email'] as $column) {
            $classes[$column] = AuditClass::Sensitive;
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
        return [
            'membership_id' => AuditReference::toOwner(Membership::class),
            'invited_by_person_id' => AuditReference::toRecord(Person::class),
            'invited_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'person_id' => AuditReference::toRecord(Person::class),
            'ended_membership_id' => AuditReference::toRecord(Membership::class),
        ];
    }

    /**
     * The trail names an invitation to a membership through its membership (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'membership_id';
    }

    /**
     * The person its membership belongs to now: the household's payer (R207); 0, which names nobody, for a
     * membership no longer on file.
     */
    #[\Override]
    public function personKey(): int
    {
        $membership = $this->membership;

        return $membership instanceof Membership ? $membership->personKey() : 0;
    }

    /**
     * Where it stands at a moment, worked out from its moments.
     *
     * @param  \DateTimeInterface  $at  The moment.
     */
    public function stateAt(\DateTimeInterface $at): MembershipInvitationState
    {
        return match (true) {
            $this->accepted_at !== null => MembershipInvitationState::Accepted,
            $this->declined_at !== null => MembershipInvitationState::Declined,
            $this->canceled_at !== null => MembershipInvitationState::Canceled,
            $this->expires_at <= $at => MembershipInvitationState::Expired,
            default => MembershipInvitationState::Pending,
        };
    }

    /**
     * The membership whose plan it offers a place on.
     *
     * @return BelongsTo<Membership, $this>
     */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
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
            'membership_id' => 'integer',
            'age_band' => 'integer',
            'invited_by_person_id' => 'integer',
            'invited_by_integration_key_id' => 'integer',
            'expires_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime',
            'declined_at' => 'immutable_datetime',
            'canceled_at' => 'immutable_datetime',
            'person_id' => 'integer',
            'ended_membership_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
