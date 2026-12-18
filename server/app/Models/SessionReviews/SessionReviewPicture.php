<?php

declare(strict_types=1);

namespace App\Models\SessionReviews;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\InstructedProgramRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Contracts\Permissions\ScopedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\SessionReviews\SessionReviewPictures;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A picture the person took at a class, added to their review of it (docs/design.md EVT-47): the record the
 * picture belongs to, kept through the stored files under the purpose {@see SessionReviewPictures::PURPOSE}. A
 * review has at most five. Its bytes never change under its id: a picture is added and removed, never replaced.
 * It keeps when an admin approved it for the program's page; who added and who approved is the audit trail's.
 * The record is removed only after its file ({@see SessionReviewPictures::remove()}).
 *
 * It is the record of the review's person, so a path that names it reaches only that person, the link of the
 * review it is under, the instructors of the review's program and a holder of the permission for every review's
 * pictures (SEC-10, PRM-15).
 *
 * @property int $id
 * @property string $public_id
 * @property int $session_review_id The review it was added to.
 * @property int $width Its width in pixels, as its header gave it.
 * @property int $height Its height in pixels, as its header gave it.
 * @property ?CarbonImmutable $approved_at When an admin approved it for the program's page; null until then.
 * @property CarbonImmutable $created_at When it was added.
 * @property CarbonImmutable $updated_at
 * @property-read SessionReview $review
 */
#[Table('session_review_pictures')]
#[Fillable(['session_review_id', 'width', 'height', 'approved_at'])]
final class SessionReviewPicture extends Model implements AuditedRecord, InstructedProgramRecord, RecordOfPerson, ScopedRecord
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
        $classes = [];
        foreach (['public_id', 'session_review_id', 'width', 'height', 'approved_at'] as $column) {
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
        return ['session_review_id' => AuditReference::toRecord(SessionReview::class)];
    }

    /**
     * The trail names a picture of a review through its review (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'session_review_id';
    }

    /**
     * The person of the review it was added to.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->loadMissing('review')->review->personKey();
    }

    /**
     * The program of the review's class, whose instructors see its pictures.
     */
    #[\Override]
    public function instructedProgramKey(): int
    {
        return $this->loadMissing('review')->review->program_id;
    }

    /**
     * Whether it is under the review a link was issued for.
     *
     * @param  Model  $subject  The record the token was issued for.
     */
    #[\Override]
    public function isUnder(Model $subject): bool
    {
        return $subject instanceof SessionReview && $subject->id === $this->session_review_id;
    }

    /**
     * The review it was added to.
     *
     * @return BelongsTo<SessionReview, $this>
     */
    public function review(): BelongsTo
    {
        return $this->belongsTo(SessionReview::class, 'session_review_id');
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
            'session_review_id' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'approved_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
