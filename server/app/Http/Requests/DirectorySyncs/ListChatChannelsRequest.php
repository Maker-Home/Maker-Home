<?php

declare(strict_types=1);

namespace App\Http\Requests\DirectorySyncs;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing the channels the chat transports can keep (docs/design.md SLK-4): one transport's
 * only, if wanted, and the page.
 */
#[Describes('Only the channels of this chat plugin, by its id. Left out for every chat plugin in use that adds and removes people in channels.', field: 'pluginId')]
#[Filter('pluginId', reads: 'plugin')]
final class ListChatChannelsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filter, then the page, whose cursor carries a chat service's own.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'pluginId' => ['sometimes', 'string', DirectorySyncFields::ID_PATTERN],
            ...$this->pageRules(),
            'cursor' => ['sometimes', 'string', 'max:'.DirectorySyncFields::CURSOR_MAX],
        ];
    }

    /**
     * The transport asked for; null for every one.
     */
    public function pluginId(): ?string
    {
        $id = $this->validated('pluginId');

        return is_string($id) ? $id : null;
    }
}
