<?php

declare(strict_types=1);

namespace App\Models\SessionReviews;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A session review (docs/design.md EVT-47): one person's answers about one class, one for each registration,
 * made when the session's attendance is handed in. It keeps its registration, the class and its program, when it
 * was answered, and whether the person lets the organization quote their words, with when they last answered
 * that. When it was asked is when it was made. Its questions, as asked, are its rows of
 * {@see SessionReviewQuestion}. Whether it is open, answered or closed is worked out and never stored. It is
 * the record of the registration's person, so a path that names it is answered only to a caller who may reach
 * that person or holds the permission to view every review (SEC-10). *
 *
 * @property int $id
 * @property string $public_id
 * @property int $registration_id The registration it is for.
 * @property int $session_id The class.
 * @property int $program_id The class's program.
 * @property ?CarbonImmutable $answered_at When it was answered; null for one not answered.
 * @property ?bool $quotable Whether the person lets the organization quote their words; null where they did not answer that.
 * @property ?CarbonImmutable $quote_answered_at When they last answered that, or withdrew it; null where they did not answer it.
 * @property CarbonImmutable $created_at When it was asked.
 * @property CarbonImmutable $updated_at
 * @property-read Registration $registration
 */
#[Table('session_reviews')]
#[Fillable(['registration_id', 'session_id', 'program_id', 'answered_at', 'quotable', 'quote_answered_at'])]
final class SessionReview extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: none holds what the person wrote, which its questions keep.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'registration_id', 'session_id', 'program_id', 'answered_at', 'quotable', 'quote_answered_at', 'created_at', 'updated_at'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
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
            'registration_id' => AuditReference::toRecord(Registration::class),
            'session_id' => AuditReference::toRecord(Session::class),
            'program_id' => AuditReference::toRecord(Program::class),
        ];
    }

    /**
     * The person of the registration it is for.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->loadMissing('registration')->registration->person_id;
    }

    /**
     * The registration it is for.
     *
     * @return BelongsTo<Registration, $this>
     */
    public function registration(): BelongsTo
    {
        return $this->belongsTo(Registration::class, 'registration_id');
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
            'session_id' => 'integer',
            'program_id' => 'integer',
            'answered_at' => 'immutable_datetime',
            'quotable' => 'boolean',
            'quote_answered_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
