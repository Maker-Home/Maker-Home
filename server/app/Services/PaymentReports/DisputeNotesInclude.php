<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Contracts\Authorizer;
use App\Contracts\Includes\GrantedToSome;
use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\PaymentReports\DisputeInclude;
use App\Http\Resources\PaymentReports\PaymentReportsDisputeNote;
use App\Models\PaymentReports\Dispute;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A dispute's notes as an include of its read (API-25, PAY-11): the first page of the list of the notes admins
 * wrote on it, the oldest first, ten to a page, which listDisputeNotes goes on from. Both build their page here,
 * so a page and its cursor are the same wherever they are read. A note names the admin who wrote it, so the list
 * and the include are given only to a caller shown the payer's admin class.
 */
final readonly class DisputeNotesInclude implements GrantedToSome, RecordInclude
{
    /** How many notes the include holds. */
    public const int SIZE = 10;

    /** The most statements a page is read in. */
    private const int STATEMENTS = 5;

    /**
     * @param  Disputes  $disputes  The disputes.
     * @param  Authorizer  $authorizer  Whether the caller is shown the admin class of the person the dispute names.
     */
    public function __construct(
        private Authorizer $authorizer,
        private Disputes $disputes,
    ) {}

    /**
     * One page of the dispute's notes, the oldest first.
     *
     * @return Page<PaymentReportsDisputeNote>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Dispute $dispute, PageRequest $page): Page|Refusal
    {
        return $this->disputes->notesPage($dispute, $page);
    }

    /**
     * Its name: notes.
     */
    #[\Override]
    public function name(): DisputeInclude
    {
        return DisputeInclude::Notes;
    }

    /**
     * The list's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyDisputeView];
    }

    /**
     * It asks no reauthentication, as the list asks none.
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
     * None: its record is no person's, and whether the caller is shown the class of the person it names is asked of
     * them alone ({@see isGrantedTo()}).
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The page of notes, their writers and the integration keys among them. Two more count the list's total.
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
        return 'listDisputeNotes';
    }

    /**
     * Ten, as the dispute's page shows them.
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
     * Only to a caller shown the admin class of the person the dispute names, as its list asks.
     *
     * @param  object  $record  The dispute, a {@see Dispute}.
     */
    #[\Override]
    public function isGrantedTo(object $record, Caller $caller): bool
    {
        return $record instanceof Dispute && $this->shows($record, $caller);
    }

    /**
     * Whether the caller is shown the admin class of the person the dispute names, which its list asks of each caller.
     */
    public function shows(Dispute $record, Caller $caller): bool
    {
        return in_array(VisibilityClass::Admin, $this->authorizer->visibleClasses($caller, $this->disputes->payerIdOf($record)), true);
    }

    /**
     * The first page of the dispute's notes, with the list's total.
     *
     * @param  object  $record  The dispute, a {@see Dispute}.
     * @return Page<PaymentReportsDisputeNote>|Refusal
     *
     * @throws \LogicException When the record is not a dispute.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Dispute) {
            throw new \LogicException('The notes are an include of a dispute.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true));
    }
}
