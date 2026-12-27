<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Sessions\SessionInclude;
use App\Http\Resources\Calendar\SessionToSign;
use App\Models\Sessions\Session;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * What a session asks to be signed, as an include of its read (API-25, EVT-9, CNT-7): the first page of the list of
 * each document it asks, once, at its current version, in order: where it asks the agreements and is not held online,
 * the agreements required for classes and events, then those its place requires; then its program's documents that
 * must be signed. Fifty to a page, which listSessionAgreements goes on from. Both build their page here, so a page
 * and its cursor are the same wherever they are read. It is public, as the session's read is.
 */
final readonly class SessionAgreementsInclude implements RecordInclude
{
    /** The most statements a page is read in. */
    private const int STATEMENTS = 10;

    /**
     * @param  SessionAgreements  $agreements  What a session asks to be signed.
     * @param  CursorPager  $pager  Pages the agreements.
     */
    public function __construct(
        private SessionAgreements $agreements,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the session's agreements, in order.
     *
     * @return Page<SessionToSign>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Session $session, PageRequest $page): Page|Refusal
    {
        $asked = array_map(static fn (array $one): SessionToSign => SessionToSign::of(['documentId' => $one['document']->public_id, 'versionNumber' => $one['version']->number, 'title' => $one['version']->title]), $this->agreements->ofEach([$session])[$session->id] ?? []);

        return $this->pager->slice($asked, $page, static fn (SessionToSign $one): string => $one->documentId->value, boundTo: 'sessionAgreements:'.$session->public_id);
    }

    /**
     * Its name: agreements.
     */
    #[\Override]
    public function name(): SessionInclude
    {
        return SessionInclude::Agreements;
    }

    /**
     * None: its list is public, as the session's read is.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [];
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
     * None: a public list asks no scope.
     *
     * @return list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return [];
    }

    /**
     * None: a session is no person's record.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The statements the session's rules and what it asks to be signed are read in.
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
        return 'listSessionAgreements';
    }

    /**
     * Fifty, the list's own default page.
     */
    #[\Override]
    public function size(): int
    {
        return PageRequest::DEFAULT_LIMIT;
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
     * The first page of the session's agreements, with the list's total.
     *
     * @param  object  $record  The session, a {@see Session}.
     * @return Page<SessionToSign>|Refusal
     *
     * @throws \LogicException When the record is not a session.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Session) {
            throw new \LogicException('The agreements are an include of a session.');
        }

        return $this->page($record, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
    }
}
