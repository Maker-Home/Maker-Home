<?php

declare(strict_types=1);

namespace App\Http\Requests\Messages;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing the catalogue of notifications (docs/design.md NTF-1): those of one group, or all, as
 * {@see NotificationListFields} reads it, a page at a time.
 */
#[Describes('Only the notifications of this group.', field: 'group')]
#[Filter('group')]
final class ListNotificationsRequest extends ApiRequest
{
    use NotificationListFields;
    use PagedRequest;

    /**
     * The filter and the page.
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
