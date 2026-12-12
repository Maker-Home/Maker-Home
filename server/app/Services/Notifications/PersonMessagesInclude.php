<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\PersonInclude;
use App\Http\Resources\Messages\MessageRecord;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Notifications\MessageFilter;
use App\Support\Refusal;

/**
 * A person's messages as an include of their read (docs/design.md API-25, R577, MSG-8, NTF-8): the first
 * page of the list of their messages, newest first, ten to a page, with no filter, which listPersonMessages
 * goes on from. Both build their page here, through the one query of the lists of messages
 * ({@see MessageQuery}) and the one maker of their answers ({@see MessageResources}), so a page and its cursor
 * are the same wherever they are read.
 */
final readonly class PersonMessagesInclude implements RecordInclude
{
    /** How many messages the include holds. */
    private const int SIZE = 10;

    /**
     * @param  MessageQuery  $query  The messages.
     * @param  MessageResources  $resources  Their answers.
     */
    public function __construct(
        private MessageQuery $query,
        private MessageResources $resources,
    ) {}

    /**
     * One page of the person's messages a filter keeps, newest first. Which broadcast a message was of, whose
     * name is the admins' own, is told only to a caller who may read broadcasts; to anyone else, the person
     * themselves among them, it is null.
     *
     * @param  Person  $person  The person.
     * @param  MessageFilter  $filter  What to keep to, beside the person.
     * @param  PageRequest  $page  The page asked for.
     * @param  Caller  $caller  Who is calling.
     * @return Page<MessageRecord>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Person $person, MessageFilter $filter, PageRequest $page, Caller $caller): Page|Refusal
    {
        $messages = $this->query->page($filter->forPerson($person->id), $page);
        if ($messages instanceof Refusal) {
            return $messages;
        }

        return $messages->withItems($this->resources->rows($messages->items, $caller));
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
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * One statement reads the page, the messages, one more than the size, and two more count the list's total;
     * then the answers' own ({@see MessageResources::statements()}).
     */
    #[\Override]
    public function statements(): int
    {
        return 3 + $this->resources->statements();
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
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
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The messages are an include of a person.');
        }

        return $this->page($record, new MessageFilter, new PageRequest(null, self::SIZE, returnTotalSize: true), $caller);
    }
}
