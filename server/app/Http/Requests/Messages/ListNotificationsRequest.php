<?php

declare(strict_types=1);

namespace App\Http\Requests\Messages;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing the catalogue of notifications (docs/design.md NTF-1, ADM-1): the search and the
 * filters of group and status, each optional, as {@see NotificationListFields} reads them, and the page.
 */
#[Describes('Words to find in the notification\'s key or its long version\'s default subject, case ignored. A notification is listed where every word is found.', field: 'search')]
#[Describes('Only the notifications of this group.', field: 'group')]
#[Describes('Only notifications that stand one of these ways for the organization, by their values with a comma between, as `on,always`: `on` and `off` for one with a switch, `always` for one always enabled.', field: 'status')]
#[Filter('search', reads: 'key')]
#[Filter('group')]
#[Filter('status', reads: 'enabled')]
final class ListNotificationsRequest extends ApiRequest
{
    use NotificationListFields;
    use PagedRequest;

    /**
     * The search and the filters, then the page.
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
