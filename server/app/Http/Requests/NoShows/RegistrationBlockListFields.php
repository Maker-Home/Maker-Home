<?php

declare(strict_types=1);

namespace App\Http\Requests\NoShows;

use App\Enums\NoShows\RegistrationBlockStatus;
use App\Support\Api\InputIdNames;

/**
 * The fields that say which blocks from registering the list of them keeps (docs/design.md ADM-1, EVT-21):
 * only those in some statuses, only one person's, each optional, as the list and a block's place in it both
 * read them.
 */
trait RegistrationBlockListFields
{
    /** How an id is written. */
    private const string ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        $status = '(?:'.implode('|', array_map(static fn (RegistrationBlockStatus $status): string => $status->value, RegistrationBlockStatus::cases())).')';

        return [
            'status' => ['sometimes', 'string', 'max:64', 'regex:/^'.$status.'(?:,'.$status.')*$/'],
            'personId' => ['sometimes', 'string', self::ID_PATTERN],
        ];
    }

    /**
     * The statuses asked for, each once, in the enum's order; none for every block.
     *
     * @return list<RegistrationBlockStatus>
     */
    public function statuses(): array
    {
        $value = $this->validated('status');
        if (! is_string($value)) {
            return [];
        }
        $named = explode(',', $value);

        return array_values(array_filter(RegistrationBlockStatus::cases(), static fn (RegistrationBlockStatus $status): bool => in_array($status->value, $named, true)));
    }

    /**
     * The person asked for, by public id; null for anyone.
     */
    public function personId(): ?string
    {
        $id = $this->validated('personId');

        return is_string($id) ? $id : null;
    }
}
