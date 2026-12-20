<?php

declare(strict_types=1);

namespace App\Http\Requests\Messages;

use App\Enums\Notifications\NotificationGroup;
use Illuminate\Validation\Rule;

/**
 * The field that says which notifications the catalogue's list keeps (docs/design.md NTF-1, ADM-1): only those
 * of one group, if wanted, as the list and a notification's place in it both read it.
 */
trait NotificationListFields
{
    /**
     * The rule of the filter.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'group' => ['sometimes', Rule::enum(NotificationGroup::class)],
        ];
    }

    /**
     * Only the notifications of this group; null for all.
     */
    public function group(): ?NotificationGroup
    {
        $group = $this->validated('group');

        return is_string($group) ? NotificationGroup::from($group) : null;
    }
}
