<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\PendingCall;
use App\ApiClient\Reference;
use App\ApiClient\ReferenceList;
use App\ApiClient\Refusal;
use App\ApiClient\SchedulableProgram;
use App\ApiClient\SchedulableProgramList;
use App\ApiClient\Session;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Sessions\AreaRows;
use App\Support\Api\WholeList;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session as SessionStore;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/teaching/{sessionId}/change-requests/move`: Ask to move, the form an instructor asks for a
 * class they teach to be moved with (EVT-11, POR-12), a page of its own that opens in the
 * modal. Its date, start time and end time, filled with what stands, in the organization's time zone.
 * Where the page knows the length its program states (`readSessionScheduling`), End time is not a field: the
 * end is shown, worked out from the start, as Schedule a class shows it, and none is sent. Where it cannot
 * know it (a person not on the program's list), End time stays a field. Then its Areas, each with the part it
 * is held for, filled with what stands (EVT-25); Reason; and Send request ({@see RequestChange}). The areas
 * offered are those `readSessionScheduling` gives a person who may schedule a class, and those the class
 * books already; for anyone else no read gives more than those.
 * A refusal comes back in the server's words, at its field, with what was typed kept; a double booking
 * comes back as Schedule a class shows it, with Move anyway beside the form's button. Where the session
 * answers that a change by this person would be made at once (`yours.mayMoveOrCancel`), the page is Move
 * this class and its button Move, and the form says so to {@see RequestChange}.
 */
final readonly class ShowAskToMove
{
    /** The page's title. */
    public const string TITLE = 'Ask to move';

    /** The page's title where the move would be made at once. */
    public const string TITLE_AT_ONCE = 'Move this class';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  Who is signed in, and whether they may schedule a class.
     * @param  PortalResponses  $responses  The page when the class cannot be read.
     * @param  OrganizationTime  $organization  The time zone every time is shown in.
     * @param  IdempotencyKeys  $keys  The key the form carries, so a second press asks once.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  SessionStore  $sessionStore  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PortalPerson $person,
        private PortalResponses $responses,
        private OrganizationTime $organization,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private SessionStore $sessionStore,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $sessionId  The class.
     */
    public function __invoke(Request $request, string $sessionId): Response
    {
        $this->access->token();
        $session = $this->pool->readSession($sessionId)->answer();
        if ($session instanceof Refusal) {
            return $this->responses->refusedPage($session, 'readSession', self::TITLE);
        }
        $zone = $this->organization->zone();
        $options = $this->options();
        $length = self::lengthOf($session, $options);
        $refused = FormFaults::fromSession($this->sessionStore)->form === RequestChange::MOVE_FORM;
        $atOnce = $session->yours?->mayMoveOrCancel === true;
        $times = [
            'date' => $session->startsAt->setTimezone($zone)->format('Y-m-d'),
            'startTime' => $session->startsAt->setTimezone($zone)->format('H:i'),
            'endTime' => $session->endsAt->setTimezone($zone)->format('H:i'),
        ];
        $date = $refused ? $request->old('date') : null;
        $start = $refused ? $request->old('startTime') : null;
        $starts = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', (is_string($date) ? $date : $times['date']).' '.(is_string($start) ? $start : $times['startTime']), $zone);
        $typedAreas = $refused ? $request->old('areas') : null;

        return new Response($this->views->make('portal.teaching.askToMove', [
            'session' => $session,
            'title' => $atOnce ? self::TITLE_AT_ONCE : self::TITLE,
            'save' => $atOnce ? 'Move' : 'Send request',
            'atOnce' => $atOnce,
            'times' => $times,
            'endShown' => $length === null ? null : ($starts instanceof \DateTimeImmutable ? $starts->modify('+'.$length.' seconds')->format('g:i a') : ''),
            'areas' => is_array($typedAreas) ? AreaRows::typed($typedAreas) : AreaRows::ofEvent($session, $this->organization),
            'areaChoices' => AreaRows::choices($options['areas'] ?? [], $session->areas ?? []),
            'faults' => FormFaults::fromSession($this->sessionStore),
            'form' => RequestChange::MOVE_FORM,
            'action' => $this->urls->route('portal.teaching.changeRequests.send', ['sessionId' => $session->id]),
            'back' => $this->urls->route('portal.teaching.session', ['sessionId' => $session->id]),
            'idempotencyKey' => $this->keys->forForm($request, RequestChange::MOVE_FORM),
        ])->render());
    }

    /**
     * What the form that schedules a class reads for this person, read together: the programs they teach,
     * with their lengths, and the areas; null where no read gives them to them.
     *
     * @return ?array{programs: list<SchedulableProgram>, areas: list<Reference>}
     */
    private function options(): ?array
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken || ! $token->schedulesSessions) {
            return null;
        }
        $personId = $token->person->id;
        $askedPrograms = $this->pool->listPersonSchedulablePrograms($personId);
        $askedAreas = $this->pool->listSessionAreas();
        $this->pool->send();
        $programs = WholeList::every($askedPrograms, fn (string $cursor): PendingCall => $this->pool->listPersonSchedulablePrograms($personId, $cursor), static fn (SchedulableProgramList $page): array => [$page->items, $page->nextCursor]);
        $areas = WholeList::every($askedAreas, fn (string $cursor): PendingCall => $this->pool->listSessionAreas($cursor), static fn (ReferenceList $page): array => [$page->items, $page->nextCursor]);

        return ['programs' => $programs instanceof Refusal ? [] : $programs, 'areas' => $areas instanceof Refusal ? [] : $areas];
    }

    /**
     * How long a class of its program is, where the page can know it; null where the program
     * states no length or the person's programs do not include it.
     *
     * @param  Session  $session  The class.
     * @param  ?array{programs: list<SchedulableProgram>, areas: list<Reference>}  $options  The person's programs; null where none can be read.
     */
    private static function lengthOf(Session $session, ?array $options): ?int
    {
        foreach ($options['programs'] ?? [] as $program) {
            if ($program->id === $session->program->id) {
                return $program->lengthSeconds;
            }
        }

        return null;
    }
}
