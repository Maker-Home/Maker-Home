<?php

declare(strict_types=1);

namespace App\Http\Requests\Items;

use App\Support\Api\InputIdNames;
use App\Support\Contract\QueryBoolean;

/**
 * The fields that say which items the list of the Store keeps (docs/design.md SVC-1, SVC-13, POR-20, EVT-45,
 * ADM-1): only the donations, or only the items that are no donation; only the items a program lists; each optional, as the list and an item's place in it both read them.
 */
trait ItemListFields
{
    /** What a program's or a session's id is. */
    private const string ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'donation' => ['sometimes', new QueryBoolean],
            'programId' => ['sometimes', 'string', self::ID_PATTERN],
        ];
    }

    /**
     * Only donations, or only the items that are no donation; null for both.
     */
    public function donation(): ?bool
    {
        $value = $this->validated('donation');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }

    /**
     * The program whose listed items are asked for; null for none.
     */
    public function programId(): ?string
    {
        $id = $this->validated('programId');

        return is_string($id) ? $id : null;
    }
}
