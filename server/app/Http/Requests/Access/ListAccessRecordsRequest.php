<?php

declare(strict_types=1);

namespace App\Http\Requests\Access;

use App\Enums\Access\AccessReason;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Http\Requests\PagedRequest;
use App\Http\Requests\Places\PlaceFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;
use App\Support\Contract\ShownWith;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;

/**
 * The input of listing the access record (docs/design.md ACC-13, SEC-8): only the checks of one person, of
 * one tool, of one area and every area inside it, or from one piece of hardware; only those allowed or
 * refused, or refused for one reason; only those answered in a range of moments; each if wanted, and the
 * page.
 */
#[Describes('Only the checks of this person, by their id.', field: 'personId')]
#[Describes('Only the checks made at this tool, by its id. It asks the permission to view that tool.', field: 'toolId')]
#[Describes('Only the checks made at this area, at an area inside it, or at a tool of either, by its id. It asks the permission to view that area.', field: 'areaId')]
#[Describes('Only the checks this piece of hardware asked for, by its id. It asks the permission to view that hardware.', field: 'hardwareId')]
#[Describes('Only the checks that allowed, or only those that refused.', field: 'allowed')]
#[Describes('Only the checks refused for this reason.', field: 'reason')]
#[Describes('Only the checks answered at or after this moment.', field: 'checkedAtFrom')]
#[Describes('Only the checks answered before this moment.', field: 'checkedAtBefore')]
#[Filter('personId', reads: 'person')]
#[Filter('toolId', shownWith: new ShownWith(Permission::AccessToolView))]
#[Filter('areaId', shownWith: new ShownWith(Permission::AccessAreaView))]
#[Filter('hardwareId', shownWith: new ShownWith(Permission::AccessHardwareView))]
#[Filter('allowed')]
#[Filter('reason')]
#[Filter('checkedAtFrom', reads: 'checkedAt')]
#[Filter('checkedAtBefore', reads: 'checkedAt')]
final class ListAccessRecordsRequest extends ApiRequest
{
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
            'allowed' => ['sometimes', new QueryBoolean],
            'reason' => ['sometimes', Rule::enum(AccessReason::class)->except([AccessReason::None])],
            'checkedAtFrom' => ['sometimes', 'string', LedgerFields::MOMENT_FORMATS],
            'checkedAtBefore' => ['sometimes', 'string', LedgerFields::MOMENT_FORMATS],
            ...$this->pageRules(),
        ];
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
     * Answered at or after this moment; null for no bound.
     */
    public function checkedAtFrom(): ?\DateTimeImmutable
    {
        return $this->moment('checkedAtFrom');
    }

    /**
     * Answered before this moment; null for no bound.
     */
    public function checkedAtBefore(): ?\DateTimeImmutable
    {
        return $this->moment('checkedAtBefore');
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

    /**
     * A moment of the query, in UTC; null when not sent.
     *
     * @param  string  $field  The field.
     */
    private function moment(string $field): ?\DateTimeImmutable
    {
        $value = $this->validated($field);

        return is_string($value) ? CarbonImmutable::parse($value)->utc()->toDateTimeImmutable() : null;
    }
}
