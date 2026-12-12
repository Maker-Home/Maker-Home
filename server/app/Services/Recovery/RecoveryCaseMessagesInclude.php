<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Recovery\RecoveryCaseInclude;
use App\Http\Resources\Messages\MessageRecord;
use App\Models\Recovery\RecoveryCase;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A case's messages as an include of its read (docs/design.md API-25, R577, PAY-26, R172): the first page
 * of the list of the messages sent about it, newest first, 25 to a page, which listRecoveryCaseMessages
 * goes on from. Both build their page in {@see RecoveryCaseMessages}, so a page and its cursor are the
 * same wherever they are read.
 */
final readonly class RecoveryCaseMessagesInclude implements RecordInclude
{
    /** How many messages the include holds. */
    public const int SIZE = 25;

    /**
     * @param  RecoveryCaseMessages  $messages  The messages.
     */
    public function __construct(private RecoveryCaseMessages $messages) {}

    /**
     * Its name: messages.
     */
    #[\Override]
    public function name(): RecoveryCaseInclude
    {
        return RecoveryCaseInclude::Messages;
    }

    /**
     * The list's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyRecoveryCaseView];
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
     * Two statements read the page: the messages, and the people they went to. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return 4;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listRecoveryCaseMessages';
    }

    /**
     * 25, as the case's page shows them.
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
     * The first page of the case's messages, with the list's total.
     *
     * @param  object  $record  The case, a {@see RecoveryCase}.
     * @param  Caller  $caller  Who is calling.
     * @return Page<MessageRecord>|Refusal
     *
     * @throws \LogicException When the record is not a case.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof RecoveryCase) {
            throw new \LogicException('The messages are an include of a recovery case.');
        }

        return $this->messages->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true), $caller);
    }
}
