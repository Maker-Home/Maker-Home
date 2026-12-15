<?php

declare(strict_types=1);

namespace App\Http\Requests\Access;

use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessReason;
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
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of listing the access record (docs/design.md ACC-13, SEC-8): only the checks of one person, of
 * one tool, of one area and every area inside it, or from one piece of hardware; only those made with one
 * action; only those allowed or
 * refused, or refused for one reason; only those that let in a member the agreements were not asked of;
 * only those answered in a range of moments, or in the days of a preset; each if wanted, and the page.
 */
#[Describes('Only the checks of this person, by their id.', field: 'personId')]
#[Describes('Only the checks made at this tool, by its id. It asks the permission to view that tool.', field: 'toolId')]
#[Describes('Only the checks made at this area, at an area inside it, or at a tool of either, by its id. It asks the permission to view that area.', field: 'areaId')]
#[Describes('Only the checks this piece of hardware asked for, by its id. It asks the permission to view that hardware.', field: 'hardwareId')]
#[Describes('Only the entries made with this action: start, acted on; ask, acted on nothing; or unlock, a door kept unlocked by itself for a session.', field: 'action')]
#[Describes('Only the checks that allowed, or only those that refused. An unlock entry counts as allowed.', field: 'allowed')]
#[Describes('Only the checks refused for this reason.', field: 'reason')]
#[Describes('Only the checks that let in a member who came from the import without asking the agreements the place requires, before the day they are asked for them, with true; only the others, with false.', field: 'agreementsNotAsked')]
#[Describes('Only the checks answered at or after this moment.', field: 'checkedAtFrom')]
#[Describes('Only the checks answered before this moment.', field: 'checkedAtBefore')]
#[Describes(DayRange::DESCRIPTION, field: 'checkedAtPreset', checkedBeyondRules: true)]
#[Filter('personId', reads: 'person')]
#[Filter('toolId', shownWith: new ShownWith(Permission::AccessToolView))]
#[Filter('areaId', shownWith: new ShownWith(Permission::AccessAreaView))]
#[Filter('hardwareId', shownWith: new ShownWith(Permission::AccessHardwareView))]
#[Filter('action')]
#[Filter('allowed')]
#[Filter('reason')]
#[Filter('agreementsNotAsked')]
#[Filter('checkedAtFrom', reads: 'checkedAt')]
#[Filter('checkedAtBefore', reads: 'checkedAt')]
#[Filter('checkedAtPreset', reads: 'checkedAt')]
#[DayRange(from: 'checkedAtFrom', to: 'checkedAtBefore', preset: 'checkedAtPreset', moments: true)]
final class ListAccessRecordsRequest extends ApiRequest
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
            'personId' => ['sometimes', 'string', PlaceFields::ID_PATTERN],
            'toolId' => ['sometimes', 'string', PlaceFields::ID_PATTERN],
            'areaId' => ['sometimes', 'string', PlaceFields::ID_PATTERN],
            'hardwareId' => ['sometimes', 'string', PlaceFields::ID_PATTERN],
            'action' => ['sometimes', Rule::enum(AccessAction::class)],
            'allowed' => ['sometimes', new QueryBoolean],
            'reason' => ['sometimes', Rule::enum(AccessReason::class)->except([AccessReason::None])],
            'agreementsNotAsked' => ['sometimes', new QueryBoolean],
            'checkedAtFrom' => ['sometimes', 'string', LedgerFields::MOMENT_FORMATS],
            'checkedAtBefore' => ['sometimes', 'string', LedgerFields::MOMENT_FORMATS],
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
     * The person asked for, by public id; null for anyone.
     */
    public function personId(): ?string
    {
        return $this->text('personId');
    }

    /**
     * The tool asked for, by public id; null for any.
     */
    public function toolId(): ?string
    {
        return $this->text('toolId');
    }

    /**
     * The area asked for, by public id; null for any.
     */
    public function areaId(): ?string
    {
        return $this->text('areaId');
    }

    /**
     * The piece of hardware asked for, by public id; null for any.
     */
    public function hardwareId(): ?string
    {
        return $this->text('hardwareId');
    }

    /**
     * The action asked for; null for both.
     */
    public function action(): ?AccessAction
    {
        $action = $this->validated('action');

        return is_string($action) ? AccessAction::from($action) : null;
    }

    /**
     * Only checks that allowed, only those that refused, or null for both.
     */
    public function allowed(): ?bool
    {
        $value = $this->validated('allowed');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }

    /**
     * The reason asked for; null for any.
     */
    public function reason(): ?AccessReason
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? AccessReason::from($reason) : null;
    }

    /**
     * Only checks that let in a member the agreements were not asked of, only the others, or null for both.
     */
    public function agreementsNotAsked(): ?bool
    {
        $value = $this->validated('agreementsNotAsked');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }

    /**
     * Answered at or after this moment, as sent or as the preset resolves now; null for no bound.
     *
     * @param  DayRanges  $ranges  Resolves a preset.
     */
    public function checkedAtFrom(DayRanges $ranges): ?\DateTimeImmutable
    {
        return $this->rangeMoments($ranges)[0];
    }

    /**
     * Answered before this moment, as sent or as the preset resolves now; null for no bound.
     *
     * @param  DayRanges  $ranges  Resolves a preset.
     */
    public function checkedAtBefore(DayRanges $ranges): ?\DateTimeImmutable
    {
        return $this->rangeMoments($ranges)[1];
    }

    /**
     * A text field of the query; null when not sent.
     *
     * @param  string  $field  The field.
     */
    private function text(string $field): ?string
    {
        $value = $this->validated($field);

        return is_string($value) ? $value : null;
    }
}
