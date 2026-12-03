<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\People\PersonReferenceHolder;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The notifications part's references to people, for a merge (docs/design.md MEM-14): every message,
 * and every message an admin wrote to or by the person, moves to the person kept, and every chat account but one at a transport where the person kept has
 * one already, which is removed. Nothing refuses a merge.
 */
final readonly class NotificationReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  MessageRecords  $messages  The messages.
     * @param  ChatAccountService  $chatAccounts  The chat accounts.
     * @param  AdminMessages  $adminMessages  The messages admins wrote.
     */
    public function __construct(
        private MessageRecords $messages,
        private ChatAccountService $chatAccounts,
        private AdminMessages $adminMessages,
    ) {}

    /**
     * Nothing here refuses a merge.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the messages, the messages admins wrote and the chat accounts.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->messages->moveForMerge($merge);
        $this->chatAccounts->moveForMerge($merge);
        $this->adminMessages->moveForMerge($merge);
    }
}
