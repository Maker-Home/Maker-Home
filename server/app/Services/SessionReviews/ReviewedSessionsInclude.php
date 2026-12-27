<?php

declare(strict_types=1);

namespace App\Services\SessionReviews;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\SessionReviews\SessionReviewSummaryInclude;
use App\Http\Resources\SessionReviews\SessionReviewSummarySession;
use App\Models\Programs\Program;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * The sessions of a program with a review asked, as an include of the read of what its reviews say (API-25,
 * EVT-47): the first page of the list of them, newest first, each with its counts, and its figures and words where
 * enough were answered, naming nobody, ten to a page, which listProgramReviewedSessions goes on from. Both build
 * their page here, so a page and its cursor are the same wherever they are read.
 */
final readonly class ReviewedSessionsInclude implements RecordInclude
{
    /** How many reviewed sessions the include holds. */
    public const int SIZE = 10;

    /** The most statements a page is read in. */
    private const int STATEMENTS = 12;

    /**
     * @param  SessionReviewSummaries  $summaries  What the program's reviews say.
     * @param  CursorPager  $pager  Pages the sessions.
     */
    public function __construct(
        private SessionReviewSummaries $summaries,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the program's reviewed sessions, newest first.
     *
     * @return Page<SessionReviewSummarySession>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Program $program, PageRequest $page): Page|Refusal
    {
        return $this->pager->slice($this->summaries->sessionsOf($program), $page, static fn (SessionReviewSummarySession $session): string => $session->session->id->value, boundTo: 'reviewedSessions:'.$program->public_id);
    }

    /**
     * Its name: sessions.
     */
    #[\Override]
    public function name(): SessionReviewSummaryInclude
    {
        return SessionReviewSummaryInclude::Sessions;
    }

    /**
     * The list's own permission, and its mine twin, which a program's instructors hold.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsSessionReviewSummaryView, Permission::EventsSessionReviewSummaryMineView];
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
     * None: it names nobody.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The statements the program's reviews are read in, their sessions, questions and pictures with them.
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
        return 'listProgramReviewedSessions';
    }

    /**
     * Ten, as the page of the program's reviews shows them.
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
     * The first page of the program's reviewed sessions, with the list's total.
     *
     * @param  object  $record  The program, a {@see Program}.
     * @return Page<SessionReviewSummarySession>|Refusal
     *
     * @throws \LogicException When the record is not a program.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Program) {
            throw new \LogicException('The reviewed sessions are an include of a program.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true));
    }
}
