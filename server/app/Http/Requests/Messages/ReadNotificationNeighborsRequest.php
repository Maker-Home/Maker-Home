<?php

declare(strict_types=1);

namespace App\Http\Requests\Messages;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of a notification's place in the catalogue of notifications (docs/design.md ADM-1, NTF-1): the
 * list's own search and filters, each optional, as {@see NotificationListFields} reads them for the list, and no page.
 */
#[Describes('Words to find in the notification\'s key or its long version\'s default subject, case ignored. A notification is listed where every word is found.', field: 'search')]
#[Describes('Only the notifications of this group.', field: 'group')]
#[Describes('Only notifications that stand one of these ways for the organization, by their values with a comma between, as `on,always`: `on` and `off` for one with a switch, `always` for one always enabled.', field: 'status')]
#[Filter('search', reads: 'key')]
#[Filter('group')]
#[Filter('status', reads: 'enabled')]
final class ReadNotificationNeighborsRequest extends ApiRequest
{
    use NotificationListFields;

    /**
     * The list's search and filters.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->listRules();
    }
}
