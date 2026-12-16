<?php

declare(strict_types=1);

namespace App\Http\Requests\Roles;

use App\Enums\Catalogue\HoldingLimitType;
use App\Support\Api\InputIdNames;
use App\Support\Permissions\GrantLimit;
use Illuminate\Validation\Rule;

/**
 * The limit of a holding as a form request takes it (docs/design.md PRM-5): `limit`, an object naming a
 * type of record and one record of it by its id, or null for a holding with no limit. Whether the role
 * can be limited to the type and whether the record is there are the operation's to answer.
 */
trait ReadsLimit
{
    /**
     * The rules of the limit, which may be left out.
     *
     * @return array<string, list<mixed>>
     */
    private static function limitRules(): array
    {
        return [
            'limit' => ['sometimes', 'nullable', 'array', 'min:1'],
            'limit.type' => ['required_with:limit', Rule::enum(HoldingLimitType::class)],
            'limit.recordId' => ['required_with:limit', 'string', 'regex:'.InputIdNames::ID_PATTERN],
        ];
    }

    /**
     * Whether a limit was sent, as an object or as null.
     */
    public function sentLimit(): bool
    {
        return array_key_exists('limit', $this->validated());
    }

    /**
     * The limit sent; null when none was, or when null was sent.
     */
    public function limit(): ?GrantLimit
    {
        $limit = $this->validated('limit');
        if (! is_array($limit)) {
            return null;
        }

        return new GrantLimit(HoldingLimitType::from((string) $limit['type']), (string) $limit['recordId']);
    }
}
