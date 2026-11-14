<?php

declare(strict_types=1);

namespace App\Models\SignIn;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One exchange of a single-purpose link for a token (docs/design.md API-19, SEC-32, PAY-26): the link,
 * and the sign-in session the token names, made with it. It is how a screen says a link was opened,
 * and how a once-only link is known to have been used. Made only through
 * {@see SinglePurposeLinkService}, and never changed.
 *
 * @property int $id
 * @property string $public_id
 * @property int $single_purpose_link_id
 * @property int $sign_in_session_id
 * @property CarbonImmutable $created_at When the link was exchanged.
 * @property CarbonImmutable $updated_at
 * @property-read SinglePurposeLink $link
 */
#[Table('link_exchanges')]
#[Fillable(['single_purpose_link_id', 'sign_in_session_id'])]
final class LinkExchange extends Model implements AuditedRecord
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
            'single_purpose_link_id' => AuditClass::Ordinary,
            'sign_in_session_id' => AuditClass::Ordinary,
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
            'single_purpose_link_id' => AuditReference::toRecord(SinglePurposeLink::class),
            'sign_in_session_id' => AuditReference::toRecord(SignInSession::class),
        ];
    }

    /**
     * The link exchanged.
     *
     * @return BelongsTo<SinglePurposeLink, $this>
     */
    public function link(): BelongsTo
    {
        return $this->belongsTo(SinglePurposeLink::class, 'single_purpose_link_id');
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
            'single_purpose_link_id' => 'integer',
            'sign_in_session_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
