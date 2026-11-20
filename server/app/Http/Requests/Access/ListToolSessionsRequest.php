<?php

declare(strict_types=1);

namespace App\Http\Requests\Access;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\DayRangeFields;
use App\Http\Requests\Ledger\LedgerFields;
use App\Http\Requests\PagedRequest;
use App\Http\Requests\Places\PlaceFields;
use App\Services\Lists\DayRanges;
use App\Support\Contract\DayRange;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;
use App\Support\Contract\ShownWith;
use Illuminate\Validation\Validator;

/**
 * The input of listing the tool sessions (docs/design.md ACC-9, ACC-13): only the sessions of one tool,
 * of one person, only those open or only those ended, only those started in a range of moments or in the
 * days of a preset; each if wanted, and the page.
 */
#[Describes('Only the sessions at this tool, by its id. It asks the permission to view that tool.', field: 'toolId')]
#[Describes('Only the sessions of this person, by their id.', field: 'personId')]
#[Describes('Only the sessions open now, or only those ended.', field: 'open')]
#[Describes('Only the sessions started at or after this moment.', field: 'startedAtFrom')]
#[Describes('Only the sessions started before this moment.', field: 'startedAtBefore')]
#[Describes(DayRange::DESCRIPTION, field: 'startedAtPreset', checkedBeyondRules: true)]
#[Filter('toolId', shownWith: new ShownWith(Permission::AccessToolView))]
#[Filter('personId', reads: 'person')]
#[Filter('open')]
#[Filter('startedAtFrom', reads: 'startedAt')]
#[Filter('startedAtBefore', reads: 'startedAt')]
#[Filter('startedAtPreset', reads: 'startedAt')]
#[DayRange(from: 'startedAtFrom', to: 'startedAtBefore', preset: 'startedAtPreset', moments: true)]
final class ListToolSessionsRequest extends ApiRequest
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
            'toolId' => ['sometimes', 'string', PlaceFields::ID_PATTERN],
            'personId' => ['sometimes', 'string', PlaceFields::ID_PATTERN],
            'open' => ['sometimes', new QueryBoolean],
            'startedAtFrom' => ['sometimes', 'string', LedgerFields::MOMENT_FORMATS],
            'startedAtBefore' => ['sometimes', 'string', LedgerFields::MOMENT_FORMATS],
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
     * The tool asked for, by public id; null for any.
     */
    public function toolId(): ?string
    {
        $value = $this->validated('toolId');

        return is_string($value) ? $value : null;
    }

    /**
     * The person asked for, by public id; null for anyone.
     */
    public function personId(): ?string
    {
        $value = $this->validated('personId');

        return is_string($value) ? $value : null;
    }

    /**
     * Only sessions open now, only those ended, or null for both.
     */
    public function open(): ?bool
    {
        $value = $this->validated('open');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }

    /**
     * Started at or after this moment, as sent or as the preset resolves now; null for no bound.
     *
     * @param  DayRanges  $ranges  Resolves a preset.
     */
    public function startedAtFrom(DayRanges $ranges): ?\DateTimeImmutable
    {
        return $this->rangeMoments($ranges)[0];
    }

    /**
     * Started before this moment, as sent or as the preset resolves now; null for no bound.
     *
     * @param  DayRanges  $ranges  Resolves a preset.
     */
    public function startedAtBefore(DayRanges $ranges): ?\DateTimeImmutable
    {
        return $this->rangeMoments($ranges)[1];
    }
}
