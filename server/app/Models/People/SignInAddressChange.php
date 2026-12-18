<?php

declare(strict_types=1);

namespace App\Models\People;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\SignIn\SignInSession;
use App\Services\People\SignInAddressService;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One change of a person's sign-in address (docs/design.md MEM-21, MSG-2, AUD-3): the address they
 * signed in with before, the one they sign in with after, and the ID check that allowed it when an
 * admin made it for them. Written in the change's own transaction by {@see SignInAddressService},
 * and never changed after but to follow a merge.
 *
 * It is what the notice to the old address and the undo read, since the contact point that held the
 * old address can be rewritten or removed by the next edit of the person's details. It also keeps what
 * only the server needs of the change (R89): the session it was made in, and whether it ends the person's
 * other sessions, which the sign-in part reads in place of anything the hook could carry. Both addresses are
 * sensitive: kept apart from the trail and removable with the rest of the person's details (AUD-8). An
 * ID check allows one change: the index on `sign_in_address_check_id` refuses a second. An undo of a
 * person's own change is a change of its own, naming the change it put back.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id The person whose sign-in address changed.
 * @property ?string $previous_address The address they signed in with before; null when they had none.
 * @property string $address The address they sign in with after.
 * @property ?int $sign_in_address_check_id The ID check an admin's change was made on; null for the person's own.
 * @property ?int $sign_in_session_id The sign-in session the person made their own change in, which stays
 *                                    when their others end; null for an admin's change and a merge's.
 * @property bool $ends_other_sessions Whether the change ends the person's other browsers' sessions: true
 *                                     for a change of the address, false for one a merge records and for
 *                                     a first sign-in address, which replaces none.
 * @property ?int $undoes_sign_in_address_change_id The change this one put back, for an undo; null otherwise.
 * @property CarbonImmutable $created_at When the change was made.
 * @property CarbonImmutable $updated_at
 */
#[Table('sign_in_address_changes')]
#[Fillable(['person_id', 'previous_address', 'address', 'sign_in_address_check_id', 'sign_in_session_id', 'ends_other_sessions', 'undoes_sign_in_address_change_id'])]
final class SignInAddressChange extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: both addresses are contact details (AUD-9).
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'previous_address' => AuditClass::Sensitive,
            'address' => AuditClass::Sensitive,
            'sign_in_address_check_id' => AuditClass::Ordinary,
            'sign_in_session_id' => AuditClass::Ordinary,
            'ends_other_sessions' => AuditClass::Ordinary,
            'undoes_sign_in_address_change_id' => AuditClass::Ordinary,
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
            'person_id' => AuditReference::toRecord(Person::class),
            'sign_in_address_check_id' => AuditReference::toRecord(SignInAddressCheck::class),
            'sign_in_session_id' => AuditReference::toRecord(SignInSession::class),
            'undoes_sign_in_address_change_id' => AuditReference::toRecord(self::class),
        ];
    }

    /**
     * The trail names the row through its person (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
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
            'sign_in_address_check_id' => 'integer',
            'sign_in_session_id' => 'integer',
            'ends_other_sessions' => 'boolean',
            'undoes_sign_in_address_change_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
