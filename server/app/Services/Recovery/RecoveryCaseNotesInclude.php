<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Recovery\RecoveryCaseInclude;
use App\Http\Resources\Recovery\RecoveryCaseNote;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryCaseNote as Note;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A case's notes as an include of its read (docs/design.md API-25, R577, PAY-26): the first page of the
 * list of the notes admins wrote on it, newest first, 25 to a page, which listRecoveryCaseNotes goes on
 * from. Both build their page here, so a page and its cursor are the same wherever they are read. A
 * note's writer is named only to a caller signed in or an integration key.
 */
final readonly class RecoveryCaseNotesInclude implements RecordInclude
{
    /** How many notes the include holds. */
    public const int SIZE = 25;

    /** The most statements a page is read in. */
    private const int STATEMENTS = 14;

    /**
     * @param  RecoveryCaseNotes  $notes  The notes.
     * @param  RecoveryReader  $reader  The case's payer.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     */
    public function __construct(
        private RecoveryCaseNotes $notes,
        private RecoveryReader $reader,
        private PersonMentions $mentions,
    ) {}

    /**
     * One page of the case's notes, newest first.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  PageRequest  $page  The page asked for.
     * @param  Caller  $caller  Who is calling.
     * @return Page<RecoveryCaseNote>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(RecoveryCase $case, PageRequest $page, Caller $caller): Page|Refusal
    {
        $notes = $this->notes->page($case, $page);
        if ($notes instanceof Refusal) {
            return $notes;
        }
        $payerId = $this->reader->payerOf($case)->publicId();
        $writers = $this->notes->writersOf($notes->items);
        $keys = $this->notes->keysOf($notes->items);
        $mentionGiven = $this->mentions->givenTo($caller);

        return $notes->withItems(array_map(static function (Note $note) use ($payerId, $writers, $keys, $mentionGiven): RecoveryCaseNote {
            $writer = $note->written_by_person_id === null ? null : ($writers[$note->written_by_person_id] ?? null);
            $key = $note->written_by_integration_key_id === null ? null : ($keys[$note->written_by_integration_key_id] ?? null);

            return RecoveryCaseNote::of($note, $payerId, $writer !== null && $mentionGiven($writer) ? $writer : null, $key);
        }, $notes->items));
    }

    /**
     * Its name: notes.
     */
    #[\Override]
    public function name(): RecoveryCaseInclude
    {
        return RecoveryCaseInclude::Notes;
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
     * The statements that read the page: the notes, the case's payer, the writers, the keys among them,
     * and what the caller sees of the writers, asked of them all at once. Two more count the list's total.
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
        return 'listRecoveryCaseNotes';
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
     * The first page of the case's notes, with the list's total.
     *
     * @param  object  $record  The case, a {@see RecoveryCase}.
     * @param  Caller  $caller  Who is calling.
     * @return Page<RecoveryCaseNote>|Refusal
     *
     * @throws \LogicException When the record is not a case.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof RecoveryCase) {
            throw new \LogicException('The notes are an include of a recovery case.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true), $caller);
    }
}
