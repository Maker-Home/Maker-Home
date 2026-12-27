<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\PendingCall;
use App\ApiClient\ReferenceList;
use App\ApiClient\Refusal;
use App\ApiClient\SchedulableProgram;
use App\ApiClient\SchedulableProgramList;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\WholeList;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/teaching/sessions/new`: the form an instructor schedules a class of a program they teach with,
 * on the member's side (EVT-11, POR-12, EVT-25), from what `listPersonSchedulablePrograms` and `listSessionAreas` answer, each read whole.
 * Program, a choice among the programs the person teaches; Date; Start time; End time, drawn where the program
 * chosen states no length, and otherwise the end worked out from its length and shown; Area, a choice
 * among the areas; and Schedule ({@see ScheduleSession}). The program chosen is the one the last sending of the form chose, or the one the address names,
 * or the first.
 * A double booking comes back as the admin's forms show it: the server's words as a warning at the area
 * and the time, what was typed kept, and Schedule anyway beside Schedule. Every other refusal comes back
 * in the server's words, at its field. While the person's second factor is not live the server refuses
 * Schedule, and the refusal leads them to give it again and sends the form once it is given.
 */
final readonly class ShowScheduleSession
{
    /** The page's title. */
    public const string TITLE = 'Schedule a session';

    /**
     * @param  PortalPerson  $person  Who is signed in.
     * @param  PortalResponses  $responses  The page when what it needs cannot be read.
     * @param  OrganizationTime  $organization  The time zone the end worked out is shown in.
     * @param  IdempotencyKeys  $keys  The key the form carries, so a second press makes no second class.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  Session  $session  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private PortalPerson $person,
        private PortalResponses $responses,
        private OrganizationTime $organization,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     */
    public function __invoke(Request $request): Response
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->responses->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::TITLE);
        }
        // Both lists are read whole, their first pages together: a form offers every program and every area.
        $personId = $token->person->id;
        $askedPrograms = $this->pool->listPersonSchedulablePrograms($personId);
        $askedAreas = $this->pool->listSessionAreas();
        $this->pool->send();
        $programs = WholeList::every($askedPrograms, fn (string $cursor): PendingCall => $this->pool->listPersonSchedulablePrograms($personId, $cursor), static fn (SchedulableProgramList $page): array => [$page->items, $page->nextCursor]);
        if ($programs instanceof Refusal) {
            return $this->responses->refusedPage($programs, 'listPersonSchedulablePrograms', self::TITLE);
        }
        $areas = WholeList::every($askedAreas, fn (string $cursor): PendingCall => $this->pool->listSessionAreas($cursor), static fn (ReferenceList $page): array => [$page->items, $page->nextCursor]);
        if ($areas instanceof Refusal) {
            return $this->responses->refusedPage($areas, 'listSessionAreas', self::TITLE);
        }
        $faults = FormFaults::fromSession($this->session);
        $refused = $faults->form === ScheduleSession::FORM;
        $wanted = $refused ? $request->old('programId') : $request->query('programId');
        $program = self::chosen($programs, is_string($wanted) ? $wanted : '');

        return new Response($this->views->make('portal.teaching.schedule', [
            'programs' => $programs,
            'areas' => $areas,
            'program' => $program,
            'ends' => $program?->lengthSeconds === null ? null : $this->endShown($program->lengthSeconds, $refused ? self::typed($request, 'date') : null, $refused ? self::typed($request, 'startTime') : null),
            'faults' => $faults,
            'form' => ScheduleSession::FORM,
            'action' => $this->urls->route('portal.teaching.sessions.create'),
            'back' => $this->urls->route('portal.teaching'),
            'idempotencyKey' => $this->keys->forForm($request, ScheduleSession::FORM),
        ])->render());
    }

    /**
     * The program chosen: the one named, where the person teaches it, or else the first.
     *
     * @param  list<SchedulableProgram>  $programs  The programs the person teaches.
     * @param  string  $programId  The program named; empty for none.
     */
    private static function chosen(array $programs, string $programId): ?SchedulableProgram
    {
        foreach ($programs as $program) {
            if ($program->id === $programId) {
                return $program;
            }
        }

        return $programs[0] ?? null;
    }

    /**
     * The end of a class of a program with a length, as the form shows it: the time it ends, where the
     * date and the start were typed, or else how long after the start.
     *
     * @param  int  $lengthSeconds  The program's length.
     * @param  ?string  $date  The date typed, `Y-m-d`; null for none.
     * @param  ?string  $start  The start typed, `H:i`; null for none.
     */
    private function endShown(int $lengthSeconds, ?string $date, ?string $start): string
    {
        $zone = $this->organization->zone();
        $starts = $date !== null && $start !== null ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date.' '.$start, $zone) : false;
        if ($starts instanceof \DateTimeImmutable) {
            return $starts->modify('+'.$lengthSeconds.' seconds')->format('g:i a');
        }

        return self::length($lengthSeconds).' after the start';
    }

    /**
     * What the last sending of the form typed in a field; null for nothing.
     *
     * @param  Request  $request  The request, with what the last sending left.
     */
    private static function typed(Request $request, string $field): ?string
    {
        $typed = $request->old($field);

        return is_string($typed) && $typed !== '' ? $typed : null;
    }

    /**
     * A length in hours and minutes, as a person reads it.
     *
     * @param  int  $seconds  The length.
     */
    private static function length(int $seconds): string
    {
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $parts = [];
        if ($hours > 0) {
            $parts[] = $hours.($hours === 1 ? ' hour' : ' hours');
        }
        if ($minutes > 0 || $parts === []) {
            $parts[] = $minutes.($minutes === 1 ? ' minute' : ' minutes');
        }

        return implode(' ', $parts);
    }
}
