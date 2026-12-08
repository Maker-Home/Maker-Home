<?php

declare(strict_types=1);

namespace App\Http\Requests\Violations;

use App\Enums\Violations\ViolationStatus;
use App\Http\Requests\Ledger\LedgerFields;
use App\Support\Contract\QueryBoolean;

/**
 * The fields that say which violations the list of them keeps (docs/design.md VIO-10, ADM-1): a person, a
 * type, some statuses, whether at a threshold, a span of moments, an area and a tool, each optional, as the
 * list and a violation's place in it both read them.
 */
trait ViolationListFields
{
    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        $status = '(?:'.implode('|', array_map(static fn (ViolationStatus $status): string => $status->value, ViolationStatus::cases())).')';

        return [
            'personId' => ['sometimes', 'string', LedgerFields::ID_PATTERN],
            'violationTypeId' => ['sometimes', 'string', LedgerFields::ID_PATTERN],
            'status' => ['sometimes', 'string', 'max:64', 'regex:/^'.$status.'(?:,'.$status.')*$/'],
            'atThreshold' => ['sometimes', new QueryBoolean],
            'occurredFrom' => ['sometimes', 'string', LedgerFields::MOMENT_FORMATS],
            'occurredBefore' => ['sometimes', 'string', LedgerFields::MOMENT_FORMATS],
            'areaId' => ['sometimes', 'string', LedgerFields::ID_PATTERN],
            'toolId' => ['sometimes', 'string', LedgerFields::ID_PATTERN],
        ];
    }

    /**
     * A record's id the list is filtered by; null for none.
     *
     * @param  string  $field  The filter.
     */
    public function idOf(string $field): ?string
    {
        $id = $this->validated($field);

        return is_string($id) ? $id : null;
    }

    /**
     * The statuses asked for, each once, in the enum's order; none for every violation.
     *
     * @return list<ViolationStatus>
     */
    public function statuses(): array
    {
        $value = $this->validated('status');
        if (! is_string($value)) {
            return [];
        }
        $named = explode(',', $value);

        return array_values(array_filter(ViolationStatus::cases(), static fn (ViolationStatus $status): bool => in_array($status->value, $named, true)));
    }

    /**
     * Whether only the violations of people at a threshold are asked for.
     */
    public function atThreshold(): bool
    {
        $value = $this->validated('atThreshold');

        return $value === true || $value === 'true';
    }

    /**
     * A moment the list is bounded by; null for none.
     *
     * @param  string  $field  `occurredFrom` or `occurredBefore`.
     */
    public function momentOf(string $field): ?\DateTimeImmutable
    {
        $value = $this->validated($field);

        return is_string($value) ? new \DateTimeImmutable($value) : null;
    }
}
