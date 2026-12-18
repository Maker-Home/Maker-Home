<?php

declare(strict_types=1);

namespace App\Models\SessionReviews;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\SessionReviews\SessionReviewQuestionType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One question of a session review, as it was asked (docs/design.md EVT-47): its place, its key, its words
 * and its type, kept on the review so a change of the setting changes no review on file, and the one answer
 * its type takes: a rating of 1 to 5, Yes or No, or the person's words. Each is null until the review is
 * answered, and stays null for a question left out.
 *
 * @property int $id
 * @property string $public_id
 * @property int $session_review_id The review.
 * @property int $position Its place among the review's questions, from 0.
 * @property string $key The question's key, as the setting gave it when it was asked.
 * @property string $text Its words, as they were asked.
 * @property SessionReviewQuestionType $type What it takes as an answer.
 * @property ?int $rating The rating given to a scale question, 1 to 5; null otherwise.
 * @property ?bool $yes The answer to a Yes or No question; null otherwise.
 * @property ?string $words The words given to a text question; null otherwise.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('session_review_questions')]
#[Fillable(['session_review_id', 'position', 'key', 'text', 'type', 'rating', 'yes', 'words'])]
final class SessionReviewQuestion extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. The person's words may say something personal, so they are sensitive (AUD-9).
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'session_review_id', 'position', 'key', 'text', 'type', 'rating', 'yes'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }
        $classes['words'] = AuditClass::Sensitive;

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
     * The trail names an answer of a review through its review (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'session_review_id';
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
            'position' => 'integer',
            'type' => SessionReviewQuestionType::class,
            'rating' => 'integer',
            'yes' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
