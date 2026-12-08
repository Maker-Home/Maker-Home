<?php

declare(strict_types=1);

namespace App\Http\Requests\ClassReviews;

use App\Enums\ClassReviews\ClassReviewPictureStanding;
use App\Enums\ClassReviews\ClassReviewState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\DayRangeFields;
use App\Http\Requests\Ledger\LedgerFields;
use App\Http\Requests\PagedRequest;
use App\Services\Lists\DayRanges;
use App\Support\Contract\DayRange;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of listing class reviews (docs/design.md EVT-47): only those of one class, of one course's
 * classes, of the classes one person teaches, of one state, those whose words may be quoted or those whose
 * may not, those with a picture waiting or approved, and those answered in a range of moments or in the days of a preset; each if wanted, and the page.
 */
#[Describes('Only the reviews of this class, by its id.', field: 'eventId')]
#[Describes('Only the reviews of this course\'s classes, by its id.', field: 'courseId')]
#[Describes('Only the reviews of the classes this person teaches, by their id.', field: 'instructorId')]
#[Describes('Only the reviews that stand so now.', field: 'state')]
#[Describes('`true` for only the reviews whose words the person lets the organization quote, `false` for only the others. Left out for both.', field: 'quotable')]
#[Describes('Only the reviews answered at or after this moment.', field: 'answeredFrom')]
#[Describes('Only the reviews answered before this moment.', field: 'answeredBefore')]
#[Describes(DayRange::DESCRIPTION, field: 'answeredPreset', checkedBeyondRules: true)]
#[Describes('`waiting` for only the reviews with a picture not yet approved for the course\'s page, `approved` for only those with a picture approved. Left out for any.', field: 'pictures')]
#[Filter('eventId', reads: 'event')]
#[Filter('courseId', reads: 'course')]
#[Filter('instructorId', reads: 'event')]
#[Filter('state')]
#[Filter('quotable')]
#[Filter('answeredFrom', reads: 'answeredAt')]
#[Filter('answeredBefore', reads: 'answeredAt')]
#[Filter('answeredPreset', reads: 'answeredAt')]
#[Filter('pictures')]
#[DayRange(from: 'answeredFrom', to: 'answeredBefore', preset: 'answeredPreset', moments: true)]
final class ListClassReviewsRequest extends ApiRequest
{
    use DayRangeFields;
    use PagedRequest;

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'eventId' => ['sometimes', 'string', LedgerFields::ID_PATTERN],
            'courseId' => ['sometimes', 'string', LedgerFields::ID_PATTERN],
            'instructorId' => ['sometimes', 'string', LedgerFields::ID_PATTERN],
            'state' => ['sometimes', Rule::enum(ClassReviewState::class)],
            'quotable' => ['sometimes', new QueryBoolean],
            'pictures' => ['sometimes', Rule::enum(ClassReviewPictureStanding::class)],
            'answeredFrom' => ['sometimes', 'string', LedgerFields::MOMENT_FORMATS],
            'answeredBefore' => ['sometimes', 'string', LedgerFields::MOMENT_FORMATS],
            ...$this->presetRules(),
            ...$this->pageRules(),
        ];
    }

    /**
     * The check the rules cannot state: a preset is not sent beside a moment.
     *
     * @return array<string, \Closure(Validator): void> The check, by the field it can fail.
     */
    public function after(): array
    {
        return $this->presetCheck();
    }

    /**
     * The class asked for, by public id; null for any.
     */
    public function eventId(): ?string
    {
        $value = $this->validated('eventId');

        return is_string($value) ? $value : null;
    }

    /**
     * The course asked for, by public id; null for any.
     */
    public function courseId(): ?string
    {
        $value = $this->validated('courseId');

        return is_string($value) ? $value : null;
    }

    /**
     * The instructor asked for, by public id; null for any.
     */
    public function instructorId(): ?string
    {
        $value = $this->validated('instructorId');

        return is_string($value) ? $value : null;
    }

    /**
     * Only reviews that stand so; null for any.
     */
    public function state(): ?ClassReviewState
    {
        $value = $this->validated('state');

        return is_string($value) ? ClassReviewState::from($value) : null;
    }

    /**
     * Only the quotable, only the others, or null for both.
     */
    public function quotable(): ?bool
    {
        $value = $this->validated('quotable');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }

    /**
     * Only reviews with a picture waiting, or with one approved; null for any.
     */
    public function pictures(): ?ClassReviewPictureStanding
    {
        $value = $this->validated('pictures');

        return is_string($value) ? ClassReviewPictureStanding::from($value) : null;
    }

    /**
     * Answered at or after this moment, as sent or as the preset resolves now; null for no bound.
     *
     * @param  DayRanges  $ranges  Resolves a preset.
     */
    public function answeredFrom(DayRanges $ranges): ?\DateTimeImmutable
    {
        return $this->rangeMoments($ranges)[0];
    }

    /**
     * Answered before this moment, as sent or as the preset resolves now; null for no bound.
     *
     * @param  DayRanges  $ranges  Resolves a preset.
     */
    public function answeredBefore(DayRanges $ranges): ?\DateTimeImmutable
    {
        return $this->rangeMoments($ranges)[1];
    }
}
