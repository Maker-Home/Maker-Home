<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\People\PersonInclude;
use App\Http\Resources\Messages\MessageRecord;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Services\Blasts\BlastBook;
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
     * @param  BlastBook  $blasts  The blasts the page's messages were of.
     */
    public function __construct(
        private MessageRecords $records,
        private BlastBook $blasts,
    ) {}

    /**
     * One page of the person's messages, newest first.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<MessageRecord>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): Page|Refusal
    {
        $messages = $this->records->pageFor($person, $page);
        if ($messages instanceof Refusal) {
            return $messages;
        }
        $owner = $person->publicId();
        $blasts = $this->blasts->findManyByKey(array_values(array_filter(array_map(static fn (Message $message): ?int => $message->blast_id, $messages->items))));

        return new Page(array_map(static fn (Message $message): MessageRecord => MessageRecord::of($message, $owner, $message->blast_id === null ? null : ($blasts[$message->blast_id] ?? null)), $messages->items), $messages->nextCursor);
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
     */
    #[\Override]
    public function permission(): Permission
    {
        return Permission::MessagesRecordView;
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
        return [TokenScope::Everything, TokenScope::PersonalToken];
    }

    /**
     * One statement reads the page, the messages, one more than the size; and one more the blasts they
     * were of, where any was.
     */
    #[\Override]
    public function statements(): int
    {
        return 2;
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
     * The first page of the person's messages.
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

        return $this->page($record, new PageRequest(null, self::SIZE));
    }
}
