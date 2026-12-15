<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\AccessAreaList;
use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Program;
use App\ApiClient\Reference;
use App\ApiClient\ReferenceList;
use App\ApiClient\Refusal;
use App\ApiClient\Session;
use App\ApiClient\SessionPublisherList;
use App\ApiClient\TaxTable;
use App\ApiClient\ToolList;
use App\Contracts\PooledReader;
use App\Http\Controllers\Admin\InstructorPay\InstructorPayGroup;
use App\Http\Controllers\Admin\Programs\ProgramTaxClasses;
use App\Http\Controllers\Admin\Sessions\Listings\ListingChoices;
use App\Http\Controllers\Admin\Sessions\Listings\ListingFieldset;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\Sessions\SessionChoices;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Sessions\SessionActions;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The reads of a session's fields, as its page, which is its form, draws them ({@see ShowSession}), asked
 * together once the session is read, each only where the caller may make it and the session says there is
 * something to read: its program (readProgram), whose facts the page draws read only (docs/design.md EVT-1),
 * and in the round after it the tax table its lines name their classes from, where it sets one apart;
 * the areas a registration may open and the tools it may let its holder use, where the session has access
 * and the admin may see them; the areas the session may be held in, where it is not over and the person may
 * change it; the places it is posted to, where the person may read them and it is no later session of a run;
 * and the organization, whose zone, currency and limit of a door kept unlocked the fields are drawn in. Each
 * read keeps the gate its own class gives it, and nothing about the session is read before the session is
 * given.
 *
 * It is bound for the request, and opening it forgets what an earlier opening asked.
 */
final class SessionFormReader implements PooledReader
{
    /** The session, as readSession answered it; null before the page opens it. */
    private ?Session $session = null;

    /** Whether the reads were asked since the page opened. */
    private bool $asked = false;

    /** @var ?PendingCall<Program> The session's program; null where it was not asked. */
    private ?PendingCall $program = null;

    /** Whether the program was made fit to show, which logs its refusal once. */
    private bool $programShown = false;

    /** The program as it is drawn, once made fit to show. */
    private Program|ShownRefusal|null $shownProgram = null;

    /** Whether the access choices are drawn: where the session has access. */
    private bool $accessShown = false;

    /** @var ?PendingCall<AccessAreaList> The areas a registration may open; null where they were not asked. */
    private ?PendingCall $accessAreas = null;

    /** @var ?PendingCall<ToolList> The tools a registration may let its holder use; null where they were not asked. */
    private ?PendingCall $accessTools = null;

    /** @var ?PendingCall<ReferenceList> The areas the session may be held in; null where they were not asked. */
    private ?PendingCall $areas = null;

    /** @var ?PendingCall<SessionPublisherList> The places it may be posted to; null where they were not asked. */
    private ?PendingCall $listings = null;

    /** Whether the read that needs the program was asked since the page opened. */
    private bool $askedAfterProgram = false;

    /** @var ?PendingCall<TaxTable> The tax table the program names its classes from; null where it was not asked. */
    private ?PendingCall $taxTable = null;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $person  Whether the person may change the session.
     * @param  OrganizationTime  $organization  The organization the fields are drawn in.
     * @param  RefusalsForPeople  $refusals  Makes a refusal of the program fit to show.
     * @param  SessionChoices  $choices  The areas to choose from.
     * @param  SessionAccessChoices  $accessChoices  The areas and tools a registration may open.
     * @param  ListingChoices  $listingChoices  Where the session is posted.
     * @param  InstructorPayGroup  $pay  A session of a class's group Instructor pay.
     * @param  ProgramTaxClasses  $taxClasses  The tax classes of the program's lines, drawn read only.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly CurrentPerson $person,
        private readonly OrganizationTime $organization,
        private readonly RefusalsForPeople $refusals,
        private readonly SessionChoices $choices,
        private readonly SessionAccessChoices $accessChoices,
        private readonly ListingChoices $listingChoices,
        private readonly InstructorPayGroup $pay,
        private readonly ProgramTaxClasses $taxClasses,
    ) {}

    /**
     * Say which session the page draws the fields of, forgetting what was asked before.
     *
     * @param  Request  $request  The page's request, with what the form's last sending left.
     * @param  Session  $session  The session, as readSession answered it.
     */
    public function open(Request $request, Session $session): void
    {
        $this->session = $session;
        $this->asked = $this->accessShown = $this->programShown = $this->askedAfterProgram = false;
        $this->shownProgram = null;
        $this->program = $this->accessAreas = $this->accessTools = $this->areas = $this->listings = $this->taxTable = null;
    }

    /**
     * Ask, once, for every read of the fields that needs only the session, where the page opened one.
     */
    #[\Override]
    public function ask(): void
    {
        $session = $this->session;
        if ($this->asked || $session === null) {
            return;
        }
        $this->asked = true;
        $this->program = $this->pool->readProgram($session->program->id);
        $this->accessShown = $session->access !== null;
        if ($this->accessShown) {
            $this->accessAreas = $this->accessChoices->askAreas($this->pool);
            $this->accessTools = $this->accessChoices->askTools($this->pool);
        }
        if ((new SessionActions($session))->times && $this->person->mayCall('changeSession')) {
            $this->areas = $this->pool->listSessionAreas(limit: SessionChoices::MOST);
        }
        $this->listings = $this->listingChoices->askForChange($this->pool, $session);
        $this->organization->ask();
    }

    /**
     * Ask, once the program is answered, for the tax table its lines name their classes from, where the
     * program's answer sets a line apart ({@see ProgramTaxClasses::askForClass()}), since it needs the program.
     */
    public function askAfterProgram(): void
    {
        if ($this->askedAfterProgram || $this->program === null) {
            return;
        }
        $this->askedAfterProgram = true;
        $this->taxTable = $this->taxClasses->askForClass($this->pool, $this->program());
    }

    /**
     * What the session's fields draw from these reads, by the names its views take: each read's answer,
     * or its refusal fit to show.
     *
     * @return array{program: Program|ShownRefusal|null, programTaxClasses: ?array{lines: list<array{0: string, 1: string, 2: string}>, refusal: ?ShownRefusal}, accessChoices: ?array{areas: list<array{id: string, name: string, depth: int, retired: bool}>|ShownRefusal|null, tools: list<array{id: string, name: string, retired: bool}>|ShownRefusal|null, unlockLimit: ?int, unlockStart: int}, areas: list<Reference>|ShownRefusal, pay: ?array{drawn: array{type: string, flatAmount: string, hourlyAmount: string, perAttendeeAmount: string, hours: string, percent: string, materialsFeeCounts: bool}, shares: list<array{personId: string, name: string, percent: string}>, fromProgram: ?bool, signature: string, currency: string, whyOff: ?string, once: bool}, listingChoices: ListingFieldset}
     *
     * @throws \LogicException When the page has not said which session it draws.
     */
    public function drawn(): array
    {
        $session = $this->session ?? throw new \LogicException('The page has not said which session it draws.');
        $this->ask();
        $this->askAfterProgram();

        return [
            'program' => $this->program(),
            'programTaxClasses' => $this->taxClasses->forClassAnswered($this->program(), $this->taxTable?->answer()),
            'accessChoices' => $this->accessShown ? $this->accessChoices->aroundAnswered($session->access, self::lengthSeconds($session), $this->accessAreas?->answer(), $this->accessTools?->answer()) : null,
            'areas' => $this->areas === null ? [] : $this->choices->areasOf($this->areas->answer()),
            'pay' => $this->pay->ofEvent($session),
            'listingChoices' => $this->listingChoices->forChangeAnswered($session, $this->listings?->answer()),
        ];
    }

    /**
     * The session's program as readProgram answered it, or its refusal fit to show, made so once.
     */
    private function program(): Program|ShownRefusal|null
    {
        if (! $this->programShown) {
            $this->programShown = true;
            $read = $this->program?->answer();
            $this->shownProgram = $read instanceof Refusal ? $this->refusals->forPerson($read, 'readProgram') : $read;
        }

        return $this->shownProgram;
    }

    /**
     * The session's length in seconds, from which a door not kept unlocked yet starts.
     *
     * @param  Session  $session  The session as readSession answered it.
     */
    private static function lengthSeconds(Session $session): int
    {
        return max(0, $session->endsAt->getTimestamp() - $session->startsAt->getTimestamp());
    }
}
