<?php

declare(strict_types=1);

namespace App\Http\Requests\SessionReviews;

use App\Enums\SessionReviews\SessionReviewPictureStatus;
use App\Enums\SessionReviews\SessionReviewState;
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
 * The input of listing session reviews (docs/design.md EVT-47): only those of one session, of one program's
 * sessions, of the sessions one person teaches, of one state, those whose words may be quoted or those whose
 * may not, those with a picture waiting or approved, and those answered in a range of moments or in the days of a preset; each if wanted, and the page.
 */
#[Describes('Only the reviews of this session, by its id.', field: 'sessionId')]
#[Describes('Only the reviews of this program\'s sessions, by its id.', field: 'programId')]
#[Describes('Only the reviews of the sessions this person teaches, by their id.', field: 'instructorId')]
#[Describes('Only the reviews that stand so now.', field: 'state')]
#[Describes('`true` for only the reviews whose words the person lets the organization quote, `false` for only the others. Left out for both.', field: 'quotable')]
#[Describes('Only the reviews answered at or after this moment.', field: 'answeredFrom')]
#[Describes('Only the reviews answered before this moment.', field: 'answeredBefore')]
#[Describes(DayRange::DESCRIPTION, field: 'answeredPreset', checkedBeyondRules: true)]
#[Describes('`waiting` for only the reviews with a picture not yet approved for the program\'s page, `approved` for only those with a picture approved. Left out for any.', field: 'pictures')]
#[Filter('sessionId', reads: 'session')]
#[Filter('programId', reads: 'program')]
#[Filter('instructorId', reads: 'session')]
#[Filter('state')]
#[Filter('quotable')]
#[Filter('answeredFrom', reads: 'answeredAt')]
#[Filter('answeredBefore', reads: 'answeredAt')]
#[Filter('answeredPreset', reads: 'answeredAt')]
#[Filter('pictures')]
#[DayRange(from: 'answeredFrom', to: 'answeredBefore', preset: 'answeredPreset', moments: true)]
final class ListSessionReviewsRequest extends ApiRequest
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
            'sessionId' => ['sometimes', 'string', LedgerFields::ID_PATTERN],
            'programId' => ['sometimes', 'string', LedgerFields::ID_PATTERN],
            'instructorId' => ['sometimes', 'string', LedgerFields::ID_PATTERN],
            'state' => ['sometimes', Rule::enum(SessionReviewState::class)],
            'quotable' => ['sometimes', new QueryBoolean],
            'pictures' => ['sometimes', Rule::enum(SessionReviewPictureStatus::class)],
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
    public function sessionId(): ?string
    {
        $value = $this->validated('sessionId');

        return is_string($value) ? $value : null;
    }

    /**
     * The program asked for, by public id; null for any.
     */
    public function programId(): ?string
    {
        $value = $this->validated('programId');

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
    public function state(): ?SessionReviewState
    {
        $value = $this->validated('state');

        return is_string($value) ? SessionReviewState::from($value) : null;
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
    public function pictures(): ?SessionReviewPictureStatus
    {
        $value = $this->validated('pictures');

        return is_string($value) ? SessionReviewPictureStatus::from($value) : null;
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
