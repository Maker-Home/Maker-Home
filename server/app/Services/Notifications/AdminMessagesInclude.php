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
use App\Http\Resources\People\AdminMessage as MessageAnswer;
use App\Http\Resources\Reference;
use App\Models\Notifications\AdminMessage;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * The messages admins wrote to a person as an include of the person's read (docs/design.md API-25, ADM-2,
 * MSG-8): the first page of the list of them, newest first, ten to a page, which listPersonAdminMessages goes
 * on from. Both build their page here, so a page and its cursor are the same wherever they are read, and the
 * answer of a message written is built here too. Each message carries its deliveries, read for the whole page
 * in one statement.
 */
final readonly class AdminMessagesInclude implements RecordInclude
{
    /** How many messages the include holds. */
    public const int SIZE = 10;

    /** The most statements a page is read in. */
    private const int STATEMENTS = 8;

    /**
     * @param  AdminMessages  $messages  The messages.
     * @param  IntegrationKeyService  $integrationKeys  The integration key that wrote one, as the answer gives it.
     * @param  PersonMentions  $mentions  Whose names the caller is given.
     */
    public function __construct(
        private AdminMessages $messages,
        private IntegrationKeyService $integrationKeys,
        private PersonMentions $mentions,
    ) {}

    /**
     * One page of the messages admins wrote to the person, newest first.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @param  Caller  $caller  Who is calling, who is given the name of a writer they may be given.
     * @return Page<MessageAnswer>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page, Caller $caller): Page|Refusal
    {
        $found = $this->messages->page($person, $page);
        if ($found instanceof Refusal) {
            return $found;
        }

        return $found->withItems($this->answers($person, $found->items, $caller));
    }

    /**
     * The answer of one message.
     *
     * @param  Person  $person  The person it was written to.
     * @param  AdminMessage  $message  The message.
     * @param  Caller  $caller  Who is calling.
     */
    public function one(Person $person, AdminMessage $message, Caller $caller): MessageAnswer
    {
        return $this->answers($person, [$message], $caller)[0];
    }

    /**
     * The answers of some messages to one person, read in a fixed number of statements.
     *
     * @param  Person  $person  The person.
     * @param  list<AdminMessage>  $messages  The messages written to them.
     * @param  Caller  $caller  Who is calling: a writer whose name they may not be given is given as none (SEC-10).
     * @return list<MessageAnswer>
     */
    private function answers(Person $person, array $messages, Caller $caller): array
    {
        $writers = array_filter($this->messages->writersOf($messages), $this->mentions->givenTo($caller));
        $keys = $this->integrationKeys->referencesOf(array_map(static fn (AdminMessage $message): ?int => $message->written_by_integration_key_id, $messages));
        $sent = $this->messages->deliveriesOf($messages);
        $owner = $person->publicId();

        return array_map(static function (AdminMessage $message) use ($writers, $keys, $sent, $owner): MessageAnswer {
            $writer = $message->written_by_person_id === null ? null : ($writers[$message->written_by_person_id] ?? null);

            return new MessageAnswer(
                $message->publicId(),
                $owner,
                $writer === null ? null : Reference::of($writer),
                $message->written_by_integration_key_id === null ? null : ($keys[$message->written_by_integration_key_id] ?? null),
                $message->text,
                $message->created_at,
                array_map(static fn (Message $notice): MessageRecord => MessageRecord::of($notice, $owner), $sent[$message->public_id] ?? []),
            );
        }, $messages);
    }

    /**
     * Its name: adminMessages.
     */
    #[\Override]
    public function name(): PersonInclude
    {
        return PersonInclude::AdminMessages;
    }

    /**
     * The list's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersAdminMessageView];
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
     * The list's own scope.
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
     * The statements that read the page: the messages, their writers, the keys among them, their deliveries,
     * and what the caller sees of the writers named. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return self::STATEMENTS;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function continuedBy(): string
    {
        return 'listPersonAdminMessages';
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
     * The first page of the messages, with the list's total.
     *
     * @param  object  $record  The person, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     * @return Page<MessageAnswer>|Refusal
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function give(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The messages admins wrote are an include of a person.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true), $caller);
    }
}
