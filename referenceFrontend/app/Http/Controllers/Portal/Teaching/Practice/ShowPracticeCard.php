<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching\Practice;

use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Services\Admin\OrganizationTime;
use App\Services\Events\RosterActions;
use App\Services\Portal\PracticeClass;
use App\Services\Portal\TeachingTime;
use App\Support\Admin\FormFaults;
use App\Support\Events\ChangeRequestWords;
use App\Support\Events\RosterLine;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/teaching/practice`: the practice class (docs/design.md POR-21, POR-12), drawn by the real
 * card's view and parts with the made-up values of {@see PracticeClass}, and with every control on it at
 * once: Start class, Scan a code, Add a walk-in, each row's marks with Check ID, Submit attendance and end
 * class, Ask to move and Ask to cancel. Every form posts to a route of its own under the practice class,
 * which changes the session and comes back here; nothing is read from the API. At the top, the banner
 * that says it is practice, with Start over. The scan panel is shown, with no camera view, and its button
 * sends the practice scan; the code panel is drawn not live, so the card is not read again.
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
        $scanned = $once['scan'];
        $pending = $this->practice->pending();

        return new Response($this->views->make('portal.teaching.card', [
            'event' => $event,
            'facts' => ShowTeachingCard::facts($event, $meeting, $zone),
            'meetings' => [],
            'rows' => array_map($this->row(...), $lines),
            'rosterRefused' => null,
            'editable' => true,
            'camera' => false,
            'submit' => [
                'label' => RosterActions::submitLabel(true),
                'action' => $this->route('submit'),
                'key' => '',
                'words' => RosterActions::counts($lines),
                'paying' => RosterActions::stillPaying($walkIn['paying']),
            ],
            'scan' => [
                'action' => $this->route('scan'),
                'answer' => $scanned['answer'] ?? null,
                'tone' => $scanned['tone'] ?? null,
                'offer' => ($scanned['notRegistered'] ?? false) ? ShowTeachingCard::WALK_IN_FORM : null,
                'early' => $scanned['tooEarly'] ?? false,
            ],
            'walkIn' => [
                'make' => ['action' => $this->route('walkInCodes'), 'key' => ''],
                'close' => $this->route('walkInCode.close'),
                'panel' => $walkIn['panel'],
                'paying' => $walkIn['paying'],
                'live' => false,
            ],
            'time' => [
                'words' => TeachingTime::timesWords($started, null, false, $zone),
                'start' => $started === null ? $this->route('start') : null,
                'end' => null,
            ],
            'faults' => new FormFaults(null, $once['refusal'], $once['done']),
            'early' => $once['early'] === null ? null : $this->early($once['early']['press'], $once['early']['words']),
            'back' => $this->urls->route('portal.teaching'),
            'pending' => $pending === null ? null : [
                'words' => ChangeRequestWords::yours($pending['type']) ?? '',
                'reason' => $pending['reason'],
                'asked' => $pending['asked']->setTimezone($zone)->format('l j F'),
                'withdraw' => $this->route('changeRequests.withdraw'),
            ],
            'ask' => $pending !== null ? null : [
                'move' => $this->route('changeRequests.move'),
                'cancel' => $this->route('changeRequests.cancel'),
                'moveWords' => ShowTeachingCard::ASK_TO_MOVE,
                'cancelWords' => ShowTeachingCard::ASK_TO_CANCEL,
            ],
            'practice' => ['banner' => PracticeClass::BANNER, 'startOver' => $this->route('startOver')],
        ])->render());
    }

    /**
     * The confirm box of a press too early: a row's Check in, or Start class, sent again confirmed.
     *
     * @param  string  $press  Which press: `start`, or `checkIn.` and the person.
     * @param  string  $words  The server's words, with the meeting's day and time.
     * @return array{words: string, action: string, method: string, confirm: string, key: ?string}
     */
    private function early(string $press, string $words): array
    {
        if ($press === 'start') {
            return ['words' => $words, 'action' => $this->route('start'), 'method' => 'put', 'confirm' => 'Start class', 'key' => null];
        }

        return ['words' => $words, 'action' => $this->person('checkIn', substr($press, strlen('checkIn.'))), 'method' => 'post', 'confirm' => 'Check in', 'key' => null];
    }

    /**
     * What one row of the kit's roster is given, as the real card gives it: the marks, and each form's
     * address under the practice class. Check ID leads to its form while it is needed; there is no photo.
     *
     * @param  RosterLine  $line  The person.
     * @return array<string, mixed>
     */
    private function row(RosterLine $line): array
    {
        $id = $line->registrationId;
        $checkIn = $this->person('checkIn', $id);
        $checkedIn = $line->checkedInAt !== null;

        return [
            'line' => $line,
            'photo' => null,
            'checkIn' => $checkIn,
            'checkInChange' => $checkedIn ? $checkIn : null,
            'noShow' => $this->person('noShow', $id),
            'completion' => $this->person('completion', $id),
            'completionForm' => null,
            'earned' => $line->earned,
            'key' => null,
            'guestsChange' => $checkedIn && $line->guests > 0 ? $checkIn : null,
            'identityCheck' => $line->identityChecked === false ? $this->person('identityCheck.show', $id) : null,
            'orientationPhoto' => null,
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
