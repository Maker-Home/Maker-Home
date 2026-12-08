<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiPool;
use App\ApiClient\NotificationPreference;
use App\ApiClient\NotificationPreferenceList;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;

/**
 * Every one of a person's choices of their notifications (docs/design.md NTF-3, POR-9), as
 * `listPersonNotificationPreferences` gives them: the first page asked for in the request's pool beside the
 * page's other reads, at the list's largest size, which holds every notification there is today, and any
 * later page asked for alone after it.
 */
final readonly class NotificationChoices
{
    /** How many choices one page lists: the list's largest. */
    public const int PAGE_SIZE = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(private ApiPool $pool) {}

    /**
     * Ask for the first page, to be sent with the page's other reads.
     *
     * @param  string  $personId  The person.
     * @return PendingCall<NotificationPreferenceList>
     */
    public function ask(string $personId): PendingCall
    {
        return $this->pool->listPersonNotificationPreferences($personId, null, self::PAGE_SIZE);
    }

    /**
     * Every choice, the first page's and each later page's, in the list's order.
     *
     * @param  string  $personId  The person.
     * @param  PendingCall<NotificationPreferenceList>  $first  The first page, as {@see ask()} asked for it.
     * @return list<NotificationPreference>|Refusal The list's refusal of any page.
     */
    public function every(string $personId, PendingCall $first): array|Refusal
    {
        $page = $first->answer();
        $choices = [];
        while (true) {
            if ($page instanceof Refusal) {
                return $page;
            }
            $choices = [...$choices, ...$page->items];
            if ($page->nextCursor === null) {
                return $choices;
            }
            $page = $this->pool->listPersonNotificationPreferences($personId, $page->nextCursor, self::PAGE_SIZE)->answer();
        }
    }
}
