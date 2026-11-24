<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching\Practice;

use App\Enums\CodePanelState;
use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Services\Admin\OrganizationTime;
use App\Services\Events\RosterActions;
use App\Services\Portal\PracticeClass;
use App\Services\Portal\TeachingTime;
use App\Support\Admin\FormFaults;
use App\Support\Events\ChangeRequestWords;
use App\Support\Events\RosterLine;
use App\Support\Portal\TeachingCardTour;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/teaching/practice`: the practice class (docs/design.md POR-21, POR-12), drawn by the real
 * card's view and parts with the made-up values of {@see PracticeClass}, each control shown when a real
 * class would show it: its meeting started minutes ago, so Start class, Mark completed and Submit attendance
 * and end class are offered, to be tried in that order; Scan a code and Add a walk-in; the code panel of
 * the code to sign, once Show code to sign is pressed for the person waiting to sign; the roster in its
 * groups, each row with its one button and More, the person's sheet ({@see PracticeMarks::sheet()}); and
 * Ask to move and Ask to cancel. Once submitted, the card is drawn as submitted, with the roster in words.
 * Every form posts to a route of its own under the practice class, which changes the session and comes
 * back here; nothing is read from the API. At the top, the one-line banner that says it is practice, with
 * Take the tour and Start over. The card draws the guided tour of the card ({@see TeachingCardTour}), to
 * start by itself the first time the person opens it in that browser: Take the tour, and that first time,
 * go first to {@see PracticePresses::tour()}, which sets the class for it, and the card it comes back to
 * starts it at once. The scan panel is shown, with no camera view, and its button sends the practice scan; the
 * code panels are drawn not live, so the card is not read again.
 */
final readonly class ShowPracticeCard
{
    /**
     * @param  PracticeClass  $practice  The practice class.
     * @param  OrganizationTime  $organization  The time zone every time is shown in.
     * @param  UrlGenerator  $urls  The practice class's routes.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private PracticeClass $practice,
        private OrganizationTime $organization,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $this->practice->ensureOffered();
        $once = $this->practice->takeOnce();
        $event = $this->practice->event();
        $meeting = $this->practice->meeting();
        $lines = $this->practice->lines();
        $zone = $this->organization->zone();
        $walkIn = $this->practice->walkIn();
        $started = $this->practice->startedAt();
        $submitted = $event->attendanceSubmittedAt !== null;
        $scanned = $once['scan'];
        $pending = $this->practice->pending();
        $times = TeachingTime::timesWords($started, $this->practice->endedAt(), $submitted, $zone);

        return new Response($this->views->make('portal.teaching.card', [
            'event' => $event,
            'whenWhere' => ShowTeachingCard::whenWhere($event, $meeting, $zone),
            'summary' => ShowTeachingCard::summary($event, $meeting, $lines, $times),
            'meetings' => [],
            'groups' => ShowTeachingCard::groups($lines, $submitted, fn (RosterLine $line): array => $this->row($line, ! $submitted)),
            'rosterRefused' => null,
            'editable' => ! $submitted,
            'submit' => $submitted ? null : [
                'label' => RosterActions::submitLabel(true),
                'action' => $this->route('submit'),
                'key' => '',
                'words' => RosterActions::counts($lines),
                'paying' => RosterActions::stillPaying($walkIn['paying']),
                'permitted' => true,
            ],
            'scan' => $submitted ? null : [
                'action' => $this->route('scan'),
                'answer' => $scanned['answer'] ?? null,
                'tone' => $scanned['tone'] ?? null,
                'offer' => ($scanned['notRegistered'] ?? false) ? ShowTeachingCard::WALK_IN_FORM : null,
                'early' => false,
            ],
            'signing' => $submitted ? null : $this->signing($lines),
            'walkIn' => $submitted ? null : [
                'make' => ['action' => $this->route('walkInCodes'), 'key' => ''],
                'close' => $this->route('walkInCode.close'),
                'panel' => $walkIn['panel'],
                'paying' => $walkIn['paying'],
                'live' => false,
            ],
            'time' => $submitted ? null : [
                'words' => $times,
                'start' => $started === null ? $this->route('start') : null,
                'end' => null,
            ],
            'faults' => new FormFaults(null, null, $once['done']),
            'early' => null,
            'back' => $this->urls->route('portal.classes'),
            'pending' => $pending === null ? null : [
                'words' => ChangeRequestWords::yours($pending['type']) ?? '',
                'reason' => $pending['reason'],
                'asked' => $pending['asked']->setTimezone($zone)->format('l j F'),
                'withdraw' => $this->route('changeRequests.withdraw'),
            ],
            'ask' => $pending !== null || $submitted ? null : [
                'move' => $this->route('changeRequests.move'),
                'cancel' => $this->route('changeRequests.cancel'),
                'moveWords' => ShowTeachingCard::ASK_TO_MOVE,
                'cancelWords' => ShowTeachingCard::ASK_TO_CANCEL,
                'atOnce' => false,
            ],
            'practice' => [
                'banner' => PracticeClass::BANNER, 'startOver' => $this->route('startOver'),
                'tour' => TeachingCardTour::tour(), 'tourAddress' => $this->route('tour'), 'tourNow' => $once['tour'],
            ],
        ])->render());
    }

    /**
     * What one row of the kit's roster is given, as the real card gives it: the marks, Check in, Mark
     * completed, since the class's one meeting has started and it grants a certification, and More, each
     * address under the practice class; there is no photo.
     *
     * @param  RosterLine  $line  The person.
     * @param  bool  $open  Whether attendance is not submitted yet.
     * @return array<string, mixed>
     */
    private function row(RosterLine $line, bool $open): array
    {
        $id = $line->registrationId;

        return [
            'line' => $line,
            'photo' => null,
            'checkIn' => $line->checkedInAt === null && ! $line->waiting() ? $this->person('checkIn', $id) : null,
            'key' => null,
            'completion' => $open ? $this->person('completion', $id) : null,
            'completionForm' => null,
            'earned' => [],
            'more' => $this->person('person', $id),
            'signing' => $open && $line->waiting() ? ['action' => $this->person('signatureRequests', $id), 'key' => '', 'permitted' => true, 'sent' => null] : null,
            'sent' => $line->waiting() ? $this->practice->sentLine($id) : null,
        ];
    }

    /**
     * The code to sign as the real card gives it: its panel, New code for the person waiting, and Close,
     * each address under the practice class; never live.
     *
     * @param  list<RosterLine>  $lines  The roster.
     * @return array{panel: ?array{state: CodePanelState, name: string, address: ?string, minutes: int, documentId: string, title: string}, newCode: ?array{action: string, key: string}, close: string, rows: array<string, mixed>, live: bool}
     */
    private function signing(array $lines): array
    {
        $waiting = array_any($lines, static fn (RosterLine $line): bool => $line->registrationId === PracticeClass::NOT_SIGNED && $line->waiting());

        return [
            'panel' => $this->practice->signingCode(),
            'newCode' => $waiting ? ['action' => $this->person('signatureRequests', PracticeClass::NOT_SIGNED), 'key' => ''] : null,
            'close' => $this->route('signingCode.close'),
            'rows' => [],
            'live' => false,
        ];
    }

    /**
     * A route of the practice class.
     *
     * @param  string  $name  Its name under `portal.teaching.practice`.
     */
    private function route(string $name): string
    {
        return $this->urls->route('portal.teaching.practice.'.$name);
    }

    /**
     * A route of the practice class for one of its people.
     *
     * @param  string  $name  Its name under `portal.teaching.practice`.
     * @param  string  $id  The person.
     */
    private function person(string $name, string $id): string
    {
        return $this->urls->route('portal.teaching.practice.'.$name, ['person' => $id]);
    }
}
