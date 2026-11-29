<?php

declare(strict_types=1);

namespace App\Http\Requests\Broadcasts;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of a broadcast's place in the list of broadcasts (docs/design.md ADM-1, MSG-4): the list's own
 * filter, optional, as {@see BroadcastListFields} reads it for the list, and no page.
 */
#[Describes('Only broadcasts that stand so.', field: 'status')]
#[Filter('status')]
final class ReadBroadcastNeighborsRequest extends ApiRequest
{
    use BroadcastListFields;

    /**
     * The list's filter.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->listRules();
    }
}
