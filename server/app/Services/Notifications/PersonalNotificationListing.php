<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Enums\Notifications\Audience;
use App\Models\People\Person;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Refusal;

/**
 * The notifications a person chooses for, as a list (docs/design.md NTF-3, POR-9, API-5): every one of the
 * catalogue that tells people one by one, in key order, held whole, filtered and then paged by the shared
 * pager. A post to a shared place is nobody's to choose, so it is not listed, and a notice to a role is
 * listed only for a person it tells now ({@see NotificationRoles::toldTo()}), so a person who holds no role
 * holds no choice of one.
 */
final readonly class PersonalNotificationListing
{
    /**
     * @param  NotificationCatalogue  $catalogue  The notifications.
     * @param  CursorPager  $pager  Pages the list.
     * @param  NotificationRoles  $roles  Which notices to a role the person is told.
     */
    public function __construct(
        private NotificationCatalogue $catalogue,
        private CursorPager $pager,
        private NotificationRoles $roles,
    ) {}

    /**
     * Every notification the person chooses for, in key order.
     *
     * @param  Person  $person  The person.
     * @return list<NotificationEntry>
     */
    public function of(Person $person): array
    {
        $told = $this->roles->toldTo($person);

        return array_values(array_filter(
            $this->catalogue->all(),
            static fn (NotificationEntry $entry): bool => $entry->audience->isPersonal() && ($entry->audience !== Audience::Role || $told($entry)),
        ));
    }

    /**
     * One page of the notifications a person chooses for.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<NotificationEntry>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): Page|Refusal
    {
        return $this->pager->slice($this->of($person), $page, static fn (NotificationEntry $entry): string => $entry->key, boundTo: 'personalNotifications');
    }
}
