<?php

declare(strict_types=1);

namespace App\Http\Requests\NoShows;

use App\Enums\NoShows\RegistrationBlockStatus;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing blocks from registering (docs/design.md EVT-21): only those in some statuses, only
 * one person's, each if wanted, and the page.
 */
#[Describes('Only blocks that stand in one of these ways now, by their values with a comma between, as `pending,active`. Left out for every block.', field: 'status')]
#[Describes('Only the blocks of this person.', field: 'personId')]
#[Filter('status')]
#[Filter('personId', reads: 'person')]
final class ListRegistrationBlocksRequest extends ApiRequest
{
    use PagedRequest;

    /** How an id is written. */
    private const string ID_PATTERN = 'regex:/^[A-Za-z0-9]{22,64}$/';

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        $status = '(?:'.implode('|', array_map(static fn (RegistrationBlockStatus $status): string => $status->value, RegistrationBlockStatus::cases())).')';

        return [
            'status' => ['sometimes', 'string', 'max:64', 'regex:/^'.$status.'(?:,'.$status.')*$/'],
            'personId' => ['sometimes', 'string', self::ID_PATTERN],
            ...$this->pageRules(),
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
