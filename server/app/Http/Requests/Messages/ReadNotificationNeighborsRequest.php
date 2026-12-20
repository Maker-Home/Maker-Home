<?php

declare(strict_types=1);

namespace App\Http\Requests\Messages;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of a notification's place in the catalogue of notifications (docs/design.md ADM-1, NTF-1): the
 * list's own filter, optional, as {@see NotificationListFields} reads it for the list, and no page.
 */
#[Describes('Only the notifications of this group.', field: 'group')]
#[Filter('group')]
final class ReadNotificationNeighborsRequest extends ApiRequest
{
    use NotificationListFields;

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
