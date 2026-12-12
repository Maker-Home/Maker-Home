<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\Refusal;
use App\Http\Controllers\Portal\Registrations\OptionChangePlace;
use App\Services\Admin\CurrentPerson;
use App\Services\Events\RosterActions;
use App\Services\Events\RosterSheet;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Events\RosterLine;
use App\Support\Portal\RosterScreens;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/teaching/{eventId}/meetings/{meetingId}/registrations/{eventRegistrationId}`: one person's
 * sheet on a class's roster (docs/design.md POR-12, EVT-9), which More on their row opens: No-show and its
 * Undo, Late, Left early, how many guests came and Undo check-in, each a form to the route the row's marks
 * always had, which comes back to the roster at the meeting ({@see RosterSheet}). The class is read as the
 * roster reads it (`readEvent`); once it is submitted no guest may change. Whether the person may take
 * its attendance is the class's own answer (`yours.mayTakeAttendance`), since an instructor holds that
 * permission for their own class alone: where it says they may not, each act is drawn disabled with the
 * kit's sentence, in place of being left out, and once its attendance is submitted the sheet shows
 * them the marks with no act. For a person waiting to sign, while the class is not
 * canceled and its attendance not submitted, Email the link (`portal.teaching.signatureRequests`, AGR-6),
 * drawn disabled the same way. Where the roster offers Mark completed, a person here is offered Did not
 * complete, which opens its form ({@see ShowMarkNotCompleted}), or its Undo once marked (EVT-10).
 */
final readonly class ShowRosterPerson
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RosterSheet  $sheet  The sheet.
     * @param  PortalResponses  $responses  The page when the class cannot be read.
     * @param  UrlGenerator  $urls  The roster's routes.
     * @param  IdempotencyKeys  $keys  The key Send carries.
     * @param  ClockInterface  $clock  Now, which says whether the last meeting has started.
     * @param  RosterScreens  $screens  The screen of each roster type, which says whether it marks completion.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private RosterSheet $sheet,
        private PortalResponses $responses,
        private UrlGenerator $urls,
        private IdempotencyKeys $keys,
        private ClockInterface $clock,
        private RosterScreens $screens,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the key Send carries.
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     *
     * @throws NotFoundHttpException For a meeting the class does not have, or a registration that is not a confirmed one of it.
     */
    public function __invoke(Request $request, string $eventId, string $meetingId, string $eventRegistrationId): Response
    {
        $this->access->token();
        $event = $this->pool->readEvent($eventId)->answer();
        if ($event instanceof Refusal) {
            return $this->responses->refusedPage($event, 'readEvent', RosterSheet::TITLE);
        }
        $meetingIds = array_map(static fn (CalendarMeeting $meeting): string => $meeting->id, $event->meetings);
        if (! in_array($meetingId, $meetingIds, true)) {
            throw new NotFoundHttpException('The class has no such meeting.');
        }
        $at = ['eventId' => $eventId, 'meetingId' => $meetingId, 'eventRegistrationId' => $eventRegistrationId];
        $open = $event->attendanceSubmittedAt === null;
        $signs = $open && $event->cancellation === null;
        $permitted = $event->yours?->mayTakeAttendance === true;
        // Did not complete is offered where Mark completed is: the last meeting has started, the class grants a certification, and its screen marks completion.
        $completes = RosterActions::submittable($event, \DateTimeImmutable::createFromInterface($this->clock->now())) && ($event->grantedCertifications ?? []) !== [] && $this->screens->for($event->rosterType)->offersCompletion();

        return $this->sheet->page($eventId, $meetingId, $eventRegistrationId, fn (RosterLine $line): array => [
            'checkIn' => $line->checkInId === null ? null : $this->urls->route('portal.teaching.checkIns', [...$at, 'eventCheckInId' => $line->checkInId]),
            'noShow' => $this->urls->route('portal.teaching.noShow', $at),
            'guestsChange' => $open,
            'email' => $signs && $line->checkInId !== null ? [
                'action' => $this->urls->route('portal.teaching.signatureRequests', [...$at, 'eventCheckInId' => $line->checkInId]),
                'keyFor' => fn (string $form): string => $this->keys->forForm($request, $form),
                'permitted' => $permitted,
            ] : null,
            'completion' => $completes ? $this->urls->route('portal.teaching.completion.clear', $at) : null,
            'notCompleted' => $completes ? $this->urls->route('portal.teaching.notCompleted.show', $at) : null,
            // The thread with the person's side of the registration (EVT-46).
            'messages' => $this->urls->route('portal.teaching.messages', ['eventId' => $eventId, 'eventRegistrationId' => $eventRegistrationId]),
        ], $permitted || $open, $this->urls->route('portal.teaching.meeting', ['eventId' => $eventId, 'meetingId' => $meetingId]), 'layouts.portal', $permitted,
            // Change option, for a class of several options whose attendance is not submitted (EVT-44).
            $open && $event->severalPricingLevels === true ? $this->urls->route('portal.registrations.option', ['eventRegistrationId' => $eventRegistrationId, OptionChangePlace::FIELD => OptionChangePlace::Teaching->value]) : null);
    }
}
