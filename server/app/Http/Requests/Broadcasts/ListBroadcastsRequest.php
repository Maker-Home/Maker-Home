<?php

declare(strict_types=1);

namespace App\Http\Requests\Broadcasts;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing the broadcasts (docs/design.md MSG-4): only broadcasts of one status, if wanted, as
 * {@see BroadcastListFields} reads it, and the page.
 */
#[Describes('Only broadcasts that stand so.', field: 'status')]
#[Filter('status')]
final class ListBroadcastsRequest extends ApiRequest
{
    use BroadcastListFields;
    use PagedRequest;

    /**
     * The filter, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            ...$this->listRules(),
            ...$this->pageRules(),
        ];
    }
}
