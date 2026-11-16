<?php

declare(strict_types=1);

namespace App\Models\SignIn;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\SignIn\SignInFactor;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\SignIn\ReauthenticationService;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A reauthentication (docs/design.md SEC-59, API-14): asked for, on one sign-in session, for one operation
 * and the records its path names, with the address on the client to send the browser back to, or with
 * none where a first-party frontend asked it for its own dialog; and, once the person has proven again,
 * when and how. Made and given only through {@see ReauthenticationService}.
 *
 * Whether a reauthentication given for one call has been used is a claim kept apart (`reauthentication_uses`), written
 * inside that call's transaction, so the record itself is written only by the person's own acts.
 *
 * @property int $id
 * @property string $public_id
 * @property int $sign_in_session_id
 * @property string $operation The operation, as the contract names it.
 * @property list<string> $record_ids The public ids its path names, in order.
 * @property ?string $return_address Null for a reauthentication a first-party frontend asked, which the server's pages never give.
 * @property ?string $state The client's value, sent back with the browser; null exactly when the address is.
 * @property CarbonImmutable $expires_at When the reauthentication can no longer be given.
 * @property ?CarbonImmutable $given_at
 * @property ?SignInFactor $given_with The factor the person proved again with.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('reauthentications')]
#[Fillable(['sign_in_session_id', 'operation', 'record_ids', 'return_address', 'state', 'expires_at', 'given_at', 'given_with'])]
final class Reauthentication extends Model implements AuditedRecord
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
            'sign_in_session_id' => AuditClass::Ordinary,
            'operation' => AuditClass::Ordinary,
            'record_ids' => AuditClass::Ordinary,
            'return_address' => AuditClass::Ordinary,
            'state' => AuditClass::Secret,
            'expires_at' => AuditClass::Ordinary,
            'given_at' => AuditClass::Ordinary,
            'given_with' => AuditClass::Ordinary,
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
        return ['sign_in_session_id' => AuditReference::toRecord(SignInSession::class)];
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
            'sign_in_session_id' => 'integer',
            'record_ids' => 'array',
            'given_with' => SignInFactor::class,
            'expires_at' => 'immutable_datetime',
            'given_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
