<?php

declare(strict_types=1);

namespace App\Http\Requests\Messages;

use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\NotificationStatus;
use App\Support\Notifications\NotificationFilter;
use Illuminate\Validation\Rule;

/**
 * The fields that say which notifications the catalogue's list keeps (docs/design.md NTF-1, ADM-1): words to
 * search for, a group and some statuses, each optional, as the list and a notification's place in it both
 * read them.
 */
trait NotificationListFields
{
    /**
     * The rules of the search and the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        $status = '(?:'.implode('|', array_map(static fn (NotificationStatus $status): string => $status->value, NotificationStatus::cases())).')';

        return [
            'search' => ['sometimes', 'string', 'min:2', 'max:100'],
            'group' => ['sometimes', Rule::enum(NotificationGroup::class)],
            'status' => ['sometimes', 'string', 'max:64', 'regex:/^'.$status.'(?:,'.$status.')*$/'],
        ];
    }

    /**
     * Which notifications are kept: the words searched for, the group and the statuses, each status once, in
     * the enum's order.
     */
    public function filter(): NotificationFilter
    {
        $group = $this->validated('group');
        $search = $this->validated('search');
        $words = is_string($search) ? preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) : [];
        $status = $this->validated('status');
        $named = is_string($status) ? explode(',', $status) : [];

        return new NotificationFilter(
            group: is_string($group) ? NotificationGroup::from($group) : null,
            statuses: array_values(array_filter(NotificationStatus::cases(), static fn (NotificationStatus $status): bool => in_array($status->value, $named, true))),
            words: $words === false ? [] : $words,
        );
    }
}
