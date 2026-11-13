<?php

declare(strict_types=1);

namespace App\Models\SignInPages;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\SignInPages\LinkKind;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\SignInAddressCheck;
use App\Models\People\WritesMoments;
use App\Models\SignIn\FreshProof;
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
 * kind does not end it. What it is for: the person it signs in or proves; the fresh proof it gives; or
 * the new sign-in address it confirms, with the ID check made for a change for another person or the
 * sign-in session in which the person asked for their own.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id
 * @property LinkKind $kind
 * @property string $fingerprint The SHA-256 of the secret, in hexadecimal.
 * @property CarbonImmutable $expires_at
 * @property ?CarbonImmutable $used_at
 * @property ?int $fresh_proof_id The fresh proof a link of that kind gives.
 * @property ?int $sign_in_address_check_id The ID check of a change made for another person.
 * @property ?int $sign_in_session_id The sign-in session a person asked for their own change in.
 * @property ?string $new_address The sign-in address a link of that kind confirms.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('sign_in_links')]
#[Fillable(['person_id', 'kind', 'fingerprint', 'expires_at', 'used_at', 'fresh_proof_id', 'sign_in_address_check_id', 'sign_in_session_id', 'new_address'])]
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
            'kind' => AuditClass::Ordinary,
            'fingerprint' => AuditClass::Secret,
            'expires_at' => AuditClass::Ordinary,
            'used_at' => AuditClass::Ordinary,
            'fresh_proof_id' => AuditClass::Ordinary,
            'sign_in_address_check_id' => AuditClass::Ordinary,
            'sign_in_session_id' => AuditClass::Ordinary,
            'new_address' => AuditClass::Sensitive,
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
        return [
            'person_id' => AuditReference::toRecord(Person::class),
            'fresh_proof_id' => AuditReference::toRecord(FreshProof::class),
            'sign_in_address_check_id' => AuditReference::toRecord(SignInAddressCheck::class),
            'sign_in_session_id' => AuditReference::toRecord(SignInSession::class),
        ];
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
            'kind' => LinkKind::class,
            'expires_at' => 'immutable_datetime',
            'used_at' => 'immutable_datetime',
            'fresh_proof_id' => 'integer',
            'sign_in_address_check_id' => 'integer',
            'sign_in_session_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
