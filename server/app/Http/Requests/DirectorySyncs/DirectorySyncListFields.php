<?php

declare(strict_types=1);

namespace App\Http\Requests\DirectorySyncs;

use App\Enums\PeopleSets\PeopleSetKey;
use Illuminate\Validation\Rule;

/**
 * The fields that say which directory syncs the list keeps (docs/design.md SLK-4, ADM-1): only those that
 * follow one set, or whose set names one record, each if wanted, as the list and a directory sync's place in
 * it both read them.
 */
trait DirectorySyncListFields
{
    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'set' => ['sometimes', Rule::enum(PeopleSetKey::class)],
            'recordId' => ['sometimes', 'string', DirectorySyncFields::ID_PATTERN],
        ];
    }

    /**
     * The set asked for; null for any.
     */
    public function set(): ?PeopleSetKey
    {
        $set = $this->validated('set');

        return is_string($set) ? PeopleSetKey::from($set) : null;
    }

    /**
     * The plan or role asked for; null for any.
     */
    public function recordId(): ?string
    {
        $id = $this->validated('recordId');

        return is_string($id) ? $id : null;
    }
}
