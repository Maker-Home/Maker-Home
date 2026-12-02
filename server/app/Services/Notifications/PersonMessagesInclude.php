<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\PersonInclude;
use App\Http\Resources\Messages\MessageRecord;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Services\Broadcasts\BroadcastBook;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A person's messages as an include of their read (docs/design.md API-25, R577, MSG-8, NTF-8): the first
 * page of the list of their messages, newest first, ten to a page, which listPersonMessages goes on
 * from. Both build their page here, so a page and its cursor are the same wherever they are read.
 */
final readonly class PersonMessagesInclude implements RecordInclude
{
    /** How many messages the include holds. */
    private const int SIZE = 10;

    /**
     * @param  MessageRecords  $records  The messages.
     * @param  BroadcastBook  $broadcasts  The broadcasts the page's messages were of.
     * @param  PermissionAnswer  $permissions  Whether the caller may read broadcasts, and so which broadcast a message was of.
     */
    public function __construct(
        private MessageRecords $records,
        private BroadcastBook $broadcasts,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * One page of the person's messages, newest first. Which broadcast a message was of, whose name is the
     * admins' own, is told only to a caller who may read broadcasts; to anyone else, the person themselves
     * among them, it is null.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @param  Caller  $caller  Who is calling.
     * @return Page<MessageRecord>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page, Caller $caller): Page|Refusal
    {
        $messages = $this->records->pageFor($person, $page);
        if ($messages instanceof Refusal) {
            return $messages;
        }
        $owner = $person->publicId();
        $broadcastKeys = array_values(array_filter(array_map(static fn (Message $message): ?int => $message->broadcast_id, $messages->items)));
        $seesBroadcasts = $broadcastKeys !== [] && $this->permissions->holdsForEveryRecord($caller, Permission::MessagesBroadcastView) === true;
        $broadcasts = $seesBroadcasts ? $this->broadcasts->findManyByKey($broadcastKeys) : [];

        return $messages->withItems(array_map(static fn (Message $message): MessageRecord => MessageRecord::of($message, $owner, $message->broadcast_id === null ? null : ($broadcasts[$message->broadcast_id] ?? null)), $messages->items));
    }

    /**
     * Its name: messages.
     */
    #[\Override]
    public function name(): PersonInclude
    {
        return PersonInclude::Messages;
    }

    /**
     * The list's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MessagesMessageView, Permission::MessagesMessageMineView];
    }

    /**
     * It asks no reauthentication.
     */
    #[\Override]
    public function reauthentication(): Reauthentication
    {
        return Reauthentication::None;
    }

    /**
     * The list's own scopes.
     *
     * @return non-empty-list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return [TokenScope::Everything];
    }

    /**
     * None: its list names no private class of the person.
     */
    #[\Override]
    public function namesClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * One statement reads the page, the messages, one more than the size; and, where any was of a broadcast,
     * one may note the caller's use of the permission to read broadcasts and one reads the broadcasts. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return 5;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function continuedBy(): string
    {
        return 'listPersonMessages';
    }

    /**
     * Ten, as an admin's page of a person shows them.
     */
    #[\Override]
    public function size(): int
    {
        return self::SIZE;
    }

    /**
     * None: it is a list.
     */
    #[\Override]
    public function resource(): ?string
    {
        return null;
    }

    /**
     * The first page of the person's messages, with the list's total.
     *
     * @param  object  $record  The person, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     * @return Page<MessageRecord>|Refusal
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function give(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The messages are an include of a person.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true), $caller);
    }
}
