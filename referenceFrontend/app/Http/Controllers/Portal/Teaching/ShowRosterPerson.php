<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\Refusal;
use App\Http\Controllers\Portal\Registrations\OptionChangePlace;
use App\Services\Admin\CurrentPerson;
use App\Services\Events\RosterSheet;
use App\Services\Portal\PortalAnswers;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Events\RosterLine;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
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
 * drawn disabled the same way.
 */
final readonly class ShowRosterPerson
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RosterSheet  $sheet  The sheet.
     * @param  PortalAnswers  $answers  The page when the class cannot be read.
     * @param  UrlGenerator  $urls  The roster's routes.
     * @param  IdempotencyKeys  $keys  The key Send carries.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private RosterSheet $sheet,
        private PortalAnswers $answers,
        private UrlGenerator $urls,
        private IdempotencyKeys $keys,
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
            return $this->answers->refusedPage($event, 'readEvent', RosterSheet::TITLE);
        }
        $meetingIds = array_map(static fn (CalendarMeeting $meeting): string => $meeting->id, $event->meetings);
        if (! in_array($meetingId, $meetingIds, true)) {
            throw new NotFoundHttpException('The class has no such meeting.');
        }
        $at = ['eventId' => $eventId, 'meetingId' => $meetingId, 'eventRegistrationId' => $eventRegistrationId];
        $open = $event->attendanceSubmittedAt === null;
        $signs = $open && $event->cancellation === null;
        $permitted = $event->yours?->mayTakeAttendance === true;

        return $this->sheet->page($eventId, $meetingId, $eventRegistrationId, fn (RosterLine $line): array => [
            'checkIn' => $line->checkInId === null ? null : $this->urls->route('portal.teaching.checkIns', [...$at, 'eventCheckInId' => $line->checkInId]),
            'noShow' => $this->urls->route('portal.teaching.noShow', $at),
            'guestsChange' => $open,
            'email' => $signs && $line->checkInId !== null ? [
                'action' => $this->urls->route('portal.teaching.signatureRequests', [...$at, 'eventCheckInId' => $line->checkInId]),
                'keyFor' => fn (string $form): string => $this->keys->forForm($request, $form),
                'permitted' => $permitted,
            ] : null,
        ], $permitted || $open, $this->urls->route('portal.teaching.meeting', ['eventId' => $eventId, 'meetingId' => $meetingId]), 'layouts.portal', $permitted,
            // Change option, for a class of several options whose attendance is not submitted (EVT-44).
            $open && $event->severalPricingLevels === true ? $this->urls->route('portal.registrations.option', ['eventRegistrationId' => $eventRegistrationId, OptionChangePlace::FIELD => OptionChangePlace::Teaching->value]) : null);
    }
}
