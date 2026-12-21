<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Http\Controllers\Portal\Registrations\OptionChangePlace;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\PortalResponses;
use App\Services\Portal\TeachingSignatureRequests;
use App\Services\Sessions\RosterActions;
use App\Services\Sessions\RosterSheet;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\RosterScreens;
use App\Support\Sessions\RosterLine;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/teaching/{sessionId}/registrations/{registrationId}`: one person's
 * sheet on a class's roster (docs/design.md POR-12, EVT-9), which More on their row opens: No-show and its
 * Undo, Late, Left early, how many guests came and Undo check-in, each a form to the route the row's marks
 * always had, which comes back to the roster ({@see RosterSheet}). The class is read as the
 * roster reads it (`readSession`); once it is submitted no guest may change. Whether the person may take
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
     * @param  ClockInterface  $clock  Now, which says whether the class has started.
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
     * @param  string  $sessionId  The class.
     * @param  string  $registrationId  The registration.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the class.
     */
    public function __invoke(Request $request, string $sessionId, string $registrationId): Response
    {
        $this->access->token();
        $session = $this->pool->readSession($sessionId)->answer();
        if ($session instanceof Refusal) {
            return $this->responses->refusedPage($session, 'readSession', RosterSheet::TITLE);
        }
        $at = ['sessionId' => $sessionId, 'registrationId' => $registrationId];
        $open = $session->attendanceSubmittedAt === null;
        $signs = $open && $session->cancellation === null;
        $permitted = $session->yours?->mayTakeAttendance === true;
        // Did not complete is offered where Mark completed is: the class has started, grants a certification, and its screen marks completion.
        $completes = RosterActions::submittable($session, \DateTimeImmutable::createFromInterface($this->clock->now())) && ($session->grantedCertifications ?? []) !== [] && $this->screens->for($session->rosterType)->offersCompletion();

        return $this->sheet->page($sessionId, $registrationId, fn (RosterLine $line): array => [
            'checkIn' => $line->checkInId === null ? null : $this->urls->route('portal.teaching.checkIns', [...$at, 'checkInId' => $line->checkInId]),
            'noShow' => $this->urls->route('portal.teaching.noShow', $at),
            'guestsChange' => $open,
            'email' => $signs && $line->checkInId !== null ? [
                'action' => $this->urls->route('portal.teaching.signatureRequests', [...$at, 'checkInId' => $line->checkInId]),
                'keyFor' => fn (string $form): string => $this->keys->forForm($request, $form),
                'codeAt' => fn (?string $documentId): string => $this->urls->route('portal.teaching.signingCode', [...$at, ...($documentId === null ? [] : [TeachingSignatureRequests::DOCUMENT => $documentId])]),
                'permitted' => $permitted,
            ] : null,
            'completion' => $completes ? $this->urls->route('portal.teaching.completion.clear', $at) : null,
            'completionForm' => $completes && count($session->grantedCertifications ?? []) > 1 ? $this->urls->route('portal.teaching.completion.show', $at) : null,
            'notCompleted' => $completes ? $this->urls->route('portal.teaching.notCompleted.show', $at) : null,
            'arrive' => $open ? ['action' => $this->urls->route('portal.teaching.checkIn', $at), 'key' => $this->keys->forForm($request, RosterActions::form('checkIn', $registrationId))] : null,
            // The thread with the person's side of the registration (EVT-46).
            'messages' => $this->urls->route('portal.teaching.messages', ['sessionId' => $sessionId, 'registrationId' => $registrationId]),
        ], $permitted || $open, $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]), 'layouts.portal', $permitted,
            // Change option, for a class of several options whose attendance is not submitted (EVT-44).
            $open && $session->severalPricingLevels === true ? $this->urls->route('portal.registrations.option', ['registrationId' => $registrationId, OptionChangePlace::FIELD => OptionChangePlace::Teaching->value]) : null);
    }
}
