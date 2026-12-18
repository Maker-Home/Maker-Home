<?php

declare(strict_types=1);

namespace App\Models\SignInPages;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\SignInPages\LinkType;
use App\Enums\SignInPages\SecurityChange;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\SignInAddressChange;
use App\Models\People\SignInAddressCheck;
use App\Models\People\WritesMoments;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Services\SignInPages\SignInLinks;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A link the sign-in pages emailed, or the command line printed (docs/design.md SEC-20, SEC-32, MEM-21,
 * SEC-59, OPS-31): made and used only through {@see SignInLinks}.
 *
 * It holds the fingerprint of the link's secret and never the secret, which lives only in the message
 * or on the terminal it went to. It works once (`used_at`), until its end, and a newer link of the same
 * type does not end it. What it is for: the person it signs in or proves; the reauthentication it gives; or
 * the new sign-in address it confirms, with the ID check made for a change for another person or the
 * sign-in session in which the person asked for their own; the change on the security page a reauthentication's
 * link allows, with the session that asked; or the change of a sign-in address an undo's link undoes.
 * Once used by a press it keeps the fingerprint of the browser session that pressed and the sign-in
 * session the press started with where it sent the browser, so a second press from that browser is answered as the first (R96).
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id
 * @property LinkType $type
 * @property string $fingerprint The SHA-256 of the secret, in hexadecimal.
 * @property CarbonImmutable $expires_at
 * @property ?CarbonImmutable $used_at
 * @property ?int $reauthentication_id The reauthentication a link of that type gives.
 * @property ?int $sign_in_address_check_id The ID check of a change made for another person.
 * @property ?int $sign_in_session_id The sign-in session a person asked for their own change in.
 * @property ?string $new_address The address a confirming link confirms, or an emailed set-up link was
 *                                sent to.
 * @property ?SecurityChange $security_change The change a security reauthentication's link allows.
 * @property ?int $sign_in_address_change_id The change of a sign-in address an undo's link undoes.
 * @property ?string $used_by_browser The SHA-256 of the pages' session id of the press that used it.
 * @property ?int $started_sign_in_session_id The sign-in session that press started.
 * @property ?string $went_to The path and query that press sent the browser on to, signed in.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('sign_in_links')]
#[Fillable(['person_id', 'type', 'fingerprint', 'expires_at', 'used_at', 'reauthentication_id', 'sign_in_address_check_id', 'sign_in_session_id', 'new_address', 'security_change', 'sign_in_address_change_id', 'used_by_browser', 'started_sign_in_session_id', 'went_to'])]
final class SignInLink extends Model implements AuditedRecord
{
    use Audited;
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
            'person_id' => AuditClass::Ordinary,
            'type' => AuditClass::Ordinary,
            'fingerprint' => AuditClass::Secret,
            'expires_at' => AuditClass::Ordinary,
            'used_at' => AuditClass::Ordinary,
            'reauthentication_id' => AuditClass::Ordinary,
            'sign_in_address_check_id' => AuditClass::Ordinary,
            'sign_in_session_id' => AuditClass::Ordinary,
            'new_address' => AuditClass::Sensitive,
            'security_change' => AuditClass::Ordinary,
            'sign_in_address_change_id' => AuditClass::Ordinary,
            'used_by_browser' => AuditClass::Secret,
            'started_sign_in_session_id' => AuditClass::Ordinary,
            'went_to' => AuditClass::Ordinary,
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
            'reauthentication_id' => AuditReference::toRecord(Reauthentication::class),
            'sign_in_address_check_id' => AuditReference::toRecord(SignInAddressCheck::class),
            'sign_in_session_id' => AuditReference::toRecord(SignInSession::class),
            'sign_in_address_change_id' => AuditReference::toRecord(SignInAddressChange::class),
            'started_sign_in_session_id' => AuditReference::toRecord(SignInSession::class),
        ];
    }

    /**
     * The trail names a sign-in link through its person (AUD-7).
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
            'type' => LinkType::class,
            'expires_at' => 'immutable_datetime',
            'used_at' => 'immutable_datetime',
            'reauthentication_id' => 'integer',
            'sign_in_address_check_id' => 'integer',
            'sign_in_session_id' => 'integer',
            'security_change' => SecurityChange::class,
            'sign_in_address_change_id' => 'integer',
            'started_sign_in_session_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
