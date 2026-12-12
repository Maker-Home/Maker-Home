<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Registrations\RegistrationInclude;
use App\Http\Resources\Reference;
use App\Http\Resources\Registrations\RegistrationMessage as MessageResource;
use App\Http\Resources\Registrations\RegistrationMessageDelivery;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Registrations\RegistrationMessage;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Notifications\MessageRecords;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A registration's messages as an include of its read (docs/design.md API-25, EVT-46): the first page of the
 * list of the messages about it, newest first, 10 to a page, which listEventRegistrationMessages goes on from.
 * Both build their page here, so a page and its cursor are the same wherever they are read, and the answer of
 * a message written is built here too. The include is given by the list's own permission, to the person, a
 * guardian, whoever registered them, the link that manages it and an instructor named on the class, as the
 * permission function reaches them, and to a caller who views registrations.
 */
final readonly class RegistrationMessagesInclude implements RecordInclude
{
    /** How many messages the include holds. */
    public const int SIZE = 10;

    /** The most statements a page is read in. */
    private const int STATEMENTS = 14;

    /**
     * @param  RegistrationMessages  $messages  The thread.
     * @param  MessageRecords  $records  The notices each message sent.
     * @param  IntegrationKeyService  $integrationKeys  The integration key that wrote one, as the answer gives it.
     * @param  PersonMentions  $mentions  Whose names the caller is given.
     */
    public function __construct(
        private RegistrationMessages $messages,
        private MessageRecords $records,
        private IntegrationKeyService $integrationKeys,
        private PersonMentions $mentions,
    ) {}

    /**
     * One page of the registration's messages, newest first.
     *
     * @param  Registration  $registration  The registration.
     * @param  PageRequest  $page  The page asked for.
     * @param  Caller  $caller  Who is calling, who is given the name of a writer they may be given.
     * @return Page<MessageResource>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Registration $registration, PageRequest $page, Caller $caller): Page|Refusal
    {
        $found = $this->messages->page($registration, $page);
        if ($found instanceof Refusal) {
            return $found;
        }

        return $found->withItems($this->getResources($registration, $found->items, $caller));
    }

    /**
     * The answer of one message.
     *
     * @param  Registration  $registration  The registration it is about.
     * @param  RegistrationMessage  $message  The message.
     * @param  Caller  $caller  Who is calling.
     */
    public function one(Registration $registration, RegistrationMessage $message, Caller $caller): MessageResource
    {
        return $this->getResources($registration, [$message], $caller)[0];
    }

    /**
     * The answers of some messages of one registration, read in a fixed number of statements.
     *
     * @param  Registration  $registration  The registration.
     * @param  list<RegistrationMessage>  $messages  Its messages.
     * @param  Caller  $caller  Who is calling: a writer whose name they may not be given, as the link that manages
     *                          the registration is given no name but its own person's, is given as none (SEC-10).
     * @return list<MessageResource>
     */
    private function getResources(Registration $registration, array $messages, Caller $caller): array
    {
        $given = $this->mentions->givenTo($caller);
        $writers = array_filter($this->messages->peopleWhoWrote($messages), $given);
        $keys = $this->integrationKeys->referencesOf(array_map(static fn (RegistrationMessage $message): ?int => $message->written_by_integration_key_id, $messages));
        $sent = $this->records->ofOrigins(array_map(static fn (RegistrationMessage $message): string => $message->public_id, $messages));
        $recipientKeys = [];
        foreach ($sent as $each) {
            foreach ($each as $notice) {
                if ($notice->person_id !== null) {
                    $recipientKeys[] = $notice->person_id;
                }
            }
        }
        $recipients = $recipientKeys === [] ? [] : array_filter(Person::query()->whereIn('id', array_values(array_unique($recipientKeys)))->get()->keyBy('id')->all(), $given);
        $personId = Person::query()->whereKey($registration->person_id)->firstOrFail()->publicId();

        return array_map(static function (RegistrationMessage $message) use ($registration, $writers, $keys, $sent, $recipients, $personId): MessageResource {
            $writer = $message->written_by_person_id === null ? null : ($writers[$message->written_by_person_id] ?? null);

            return new MessageResource(
                $message->publicId(),
                $registration->publicId(),
                $writer === null ? null : Reference::of($writer),
                $message->written_by_integration_key_id === null ? null : ($keys[$message->written_by_integration_key_id] ?? null),
                $message->written_as,
                $message->arrived_by,
                $message->text,
                $message->attachments_dropped,
                $message->created_at,
                array_map(static function (Message $notice) use ($recipients): RegistrationMessageDelivery {
                    $recipient = $notice->person_id === null ? null : ($recipients[$notice->person_id] ?? null);

                    return new RegistrationMessageDelivery($recipient === null ? null : Reference::of($recipient), $notice->channel, $notice->state, $notice->sent_at);
                }, $sent[$message->public_id] ?? []),
                $personId,
                $registration,
            );
        }, $messages);
    }

    /**
     * Its name: messages.
     */
    #[\Override]
    public function name(): RegistrationInclude
    {
        return RegistrationInclude::Messages;
    }

    /**
     * The list's own permission, the every-record key first and its mine twin.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsEventRegistrationMessageView, Permission::EventsEventRegistrationMessageMineView];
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
     * The list's own scopes: everything, and the link that manages the registration.
     *
     * @return non-empty-list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return [TokenScope::Everything, TokenScope::ManageRegistrationLink];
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
     * The statements that read the page: the messages, their writers, the keys among them, the notices they
     * sent, the recipients and the person registered, and what the caller sees of the people named. Two more
     * count the list's total.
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
    public function getListOperationId(): string
    {
        return 'listEventRegistrationMessages';
    }

    /**
     * 10, as the registration's page shows them.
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
     * The first page of the registration's messages, with the list's total.
     *
     * @param  object  $record  The registration, a {@see Registration}.
     * @param  Caller  $caller  Who is calling.
     * @return Page<MessageResource>|Refusal
     *
     * @throws \LogicException When the record is not a registration.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Registration) {
            throw new \LogicException('The messages are an include of a registration.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true), $caller);
    }
}
