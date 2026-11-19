<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\EventAudience;
use App\ApiClient\EventChangeRequestType;
use App\ApiClient\RefusalCode;
use App\ApiClient\WhoCanCome;
use App\Enums\CodePanelState;
use App\Enums\ScanTone;
use App\Services\Admin\OrganizationTime;
use App\Services\Events\RosterActions;
use App\Support\Api\ShownRefusal;
use App\Support\Events\RosterLine;
use Illuminate\Contracts\Session\Session;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The practice class on the Teaching page (docs/design.md POR-21, POR-12): a class of made-up people that
 * the real card's view draws, where every control can be pressed and nothing is saved, charged or sent.
 * It calls no operation of the API. What was pressed is one key of the frontend's session,
 * {@see self::SESSION}, until Start over or sign-out; submitting attendance clears it, and leaves only the
 * mark that the list says so once.
 *
 * The class is "Practice class": one meeting, today, two hours after the card was first opened since Start
 * over, so the first Start class, Check in or scan is too early and asks to be confirmed, once. It is timed,
 * and its one certification requires an ID check. Its people are each named for the case they start in,
 * and Walk-in Person joins by the event walk-in. A scan reads no code: each press gives the next answer of
 * {@see self::SCANS}, then round again. Nobody scans a practice code, so each other press on the card moves
 * the code panel one step: paying, then Walk-in Person on the roster; a code made after that runs out.
 *
 * Where the server writes the words, the sentences here are the server's own as it writes them, with the
 * made-up names in them; every other word is the real card's, from the functions that write it.
 */
final readonly class PracticeClass
{
    /** The one key of the session the practice class keeps. */
    public const string SESSION = 'teaching.practice';

    /** The class's title. */
    public const string TITLE = 'Practice class';

    /** The certification the class grants. */
    public const string CERTIFICATION = 'Practice certification';

    /** What the code panel's code holds: words, and no address. */
    public const string CODE = 'Practice code';

    /** The sentence the list says once practice attendance is submitted. */
    public const string DONE = 'Practice attendance submitted. Nothing was saved.';

    /** The banner at the top of the practice card. */
    public const string BANNER = 'Practice class. These people are made up, and nothing here is saved, charged or sent.';

    /** The id the class and its meeting are given. */
    public const string ID = 'practice';

    /** The person who joins by the walk-in. */
    public const string WALK_IN = 'walkIn';

    /** The pattern of a person's id in an address. */
    public const string PERSON_PATTERN = 'sample|guests|noWaiver|noIdCheck|walkIn';

    /**
     * The people, in the roster's order, by name: each one's name, the guests they bring, whether they
     * signed the waiver and whether their ID check is on record as they start.
     */
    private const array PEOPLE = [
        'guests' => ['name' => 'Person with guests', 'guests' => 3, 'waiver' => true, 'idChecked' => true],
        'noWaiver' => ['name' => 'Person without a waiver', 'guests' => 0, 'waiver' => false, 'idChecked' => true],
        'noIdCheck' => ['name' => 'Person without an ID check', 'guests' => 0, 'waiver' => true, 'idChecked' => false],
        'sample' => ['name' => 'Sample Person', 'guests' => 0, 'waiver' => true, 'idChecked' => true],
        self::WALK_IN => ['name' => 'Walk-in Person', 'guests' => 0, 'waiver' => true, 'idChecked' => true],
    ];

    /** The answers a scan gives, in order, then round again. */
    private const array SCANS = ['checkedIn', 'already', 'waiver', 'otherClass', 'canceled', 'notRegistered', 'unknown'];

    /** The server's words for a pass of another class (CheckInScans), with the made-up class's title and day. */
    private const string OTHER_CLASS = 'This pass is for another class, Sample Class, on %s.';

    /** The server's words for a registration canceled (CheckIns). */
    private const string CANCELED = 'That registration was canceled.';

    /** The server's words for a person not registered (CheckInScans). */
    private const string NOT_REGISTERED = 'This person is not registered for this class.';

    /** The server's words for a code not known (CheckInScans). */
    private const string UNKNOWN = 'This code is not known. Ask the person to show their badge or their pass again.';

    /** The server's words for a press too early (EarlyStarts): the meeting's day, its time, and the question. */
    private const string TOO_EARLY = 'This class starts %s at %s. %s';

    /** The server's question of a check-in too early. */
    private const string CHECK_IN_ANYWAY = 'Check in anyway?';

    /** The server's question of Start class too early. */
    private const string START_ANYWAY = 'Start it anyway?';

    /** The server's words where one person marked completed has no ID check (AttendanceSubmissions). */
    private const string ID_CHECK_NEEDED = 'A person marked as completed has no ID check on record. Record their ID check, or clear the mark, before submitting attendance.';

    /** The server's words where several people marked completed have no ID check (AttendanceSubmissions). */
    private const string ID_CHECKS_NEEDED = 'Some people marked as completed have no ID checks on record. Record their ID checks, or clear the marks, before submitting attendance.';

    /** How long after the card is first opened the meeting starts, and how long it lasts. */
    private const string HOURS = '+2 hours';

    /**
     * @param  Session  $session  The frontend's session, which keeps what was pressed.
     * @param  ClockInterface  $clock  Now.
     * @param  OrganizationTime  $organization  The time zone every time is shown in.
     * @param  PortalPerson  $person  Who is signed in, to whom Teaching is offered.
     */
    public function __construct(
        private Session $session,
        private ClockInterface $clock,
        private OrganizationTime $organization,
        private PortalPerson $person,
    ) {}

    /**
     * Refuse the practice class to a person the Teaching entry is not offered to, as a page that is not there.
     *
     * @throws NotFoundHttpException For a person who neither teaches nor may schedule a class.
     */
    public function ensureOffered(): void
    {
        if (! TeachingClasses::offered($this->person)) {
            throw new NotFoundHttpException('Teaching is not offered to this person.');
        }
    }

    /**
     * The class, as the card draws it: its one meeting, the people registered and their guests, its one
     * certification, its ID check, its instructor and the request that waits.
     */
    public function event(): CalendarEvent
    {
        $meeting = $this->meeting();
        $lines = $this->lines();

        return new CalendarEvent(
            id: self::ID, title: self::TITLE, whoCanCome: new WhoCanCome(EventAudience::Everyone, []), meetings: [$meeting], whole: true,
            cancellation: null, forWhom: null, description: null, type: null, course: null, categories: null, place: null, registration: null,
            seats: null, prices: null, priceFor: null, asks: null, waiverAsked: true, dateOfBirthAsked: null, over: false, move: null, terms: null,
            yours: null, note: null, guestLimit: null, requiredCertifications: null, grantedCertifications: null, waitlistMode: null, instructors: null,
            registeredCount: count($lines), registeredGuestCount: array_sum(array_map(static fn (RosterLine $line): int => $line->guests, $lines)),
            asksIdentityCheck: true, attendanceSubmittedAt: null, teachingClosedAt: null, pendingChangeRequest: null,
        );
    }

    /**
     * The one meeting: two hours after the card was first opened since Start over, for two hours, with the
     * people checked in and their guests there.
     */
    public function meeting(): CalendarMeeting
    {
        $starts = $this->startsAt();
        $lines = array_filter($this->lines(), static fn (RosterLine $line): bool => $line->checkedInAt !== null);

        return new CalendarMeeting(
            self::ID, $starts, $starts->modify(self::HOURS), $starts->setTimezone($this->organization->zone())->format('Y-m-d'),
            count($lines), count(array_filter($this->lines(), static fn (RosterLine $line): bool => $line->noShow)),
            array_sum(array_map(static fn (RosterLine $line): int => $line->guestsPresent ?? 0, $lines)),
        );
    }

    /**
     * The roster, by name, each person as the card's row is given them; Walk-in Person once they joined.
     *
     * @return list<RosterLine>
     */
    public function lines(): array
    {
        $state = $this->state();
        $lines = [];
        foreach (self::PEOPLE as $id => $person) {
            if ($id === self::WALK_IN && ! $state['joined']) {
                continue;
            }
            $marks = $state['people'][$id] ?? [];
            $in = $marks['in'] ?? null;
            $checkedIn = is_int($in) ? (new \DateTimeImmutable('@'.$in)) : null;
            $completed = ($marks['completed'] ?? false) === true;
            $lines[] = new RosterLine(
                registrationId: $id, name: $person['name'], guests: $person['guests'], waiverSigned: $person['waiver'], hasPhoto: false,
                checkInId: $checkedIn !== null || ($marks['arrived'] ?? false) === true ? $id : null, checkedInAt: $checkedIn,
                late: ($marks['late'] ?? false) === true, leftEarly: ($marks['leftEarly'] ?? false) === true, noShow: ($marks['noShow'] ?? false) === true,
                completed: $completed, attended: $checkedIn !== null, arrived: ($marks['arrived'] ?? false) === true,
                earned: $completed ? [self::CERTIFICATION] : [], guestsPresent: $checkedIn !== null ? ($marks['guestsPresent'] ?? $person['guests']) : null,
                identityChecked: ($marks['idChecked'] ?? $person['idChecked']) === true, hasOrientationPhoto: false,
            );
        }

        return $lines;
    }

    /**
     * The name of a person of the class; null for none, or for Walk-in Person before they joined.
     *
     * @param  string  $id  The person.
     */
    public function nameOf(string $id): ?string
    {
        if (! array_key_exists($id, self::PEOPLE) || ($id === self::WALK_IN && ! $this->state()['joined'])) {
            return null;
        }

        return self::PEOPLE[$id]['name'];
    }

    /**
     * When Start class was pressed; null while it was not.
     */
    public function startedAt(): ?\DateTimeImmutable
    {
        $started = $this->state()['started'];

        return $started === null ? null : new \DateTimeImmutable('@'.$started);
    }

    /**
     * The code panel and the people paying: null where no panel is drawn, and otherwise its state, the
     * name of the person on the roster for a code used, and the words its code holds while it is open.
     *
     * @return array{panel: ?array{state: CodePanelState, name: string, address: ?string}, paying: int}
     */
    public function walkIn(): array
    {
        $state = $this->state();
        $stage = CodePanelState::tryFrom($state['walkIn'] ?? '');

        return [
            'panel' => $stage === null ? null : ['state' => $stage, 'name' => $stage === CodePanelState::Used ? self::PEOPLE[self::WALK_IN]['name'] : '', 'address' => $stage === CodePanelState::Open ? self::CODE : null],
            'paying' => $stage === CodePanelState::Paying ? 1 : 0,
        ];
    }

    /**
     * The request to move or cancel the class that waits: its type, its reason and when it was asked; null
     * where none waits.
     *
     * @return ?array{type: EventChangeRequestType, reason: string, asked: \DateTimeImmutable}
     */
    public function pending(): ?array
    {
        $pending = $this->state()['pending'];
        $type = is_array($pending) ? EventChangeRequestType::tryFrom((string) ($pending['type'] ?? '')) : null;
        if (! is_array($pending) || $type === null) {
            return null;
        }

        return ['type' => $type, 'reason' => (string) ($pending['reason'] ?? ''), 'asked' => new \DateTimeImmutable('@'.(int) ($pending['asked'] ?? 0))];
    }

    /**
     * What the last press left for the card, taken once as a flashed answer is: the scan panel's answer,
     * the confirm box of a press too early with its words, a refusal at the top and the sentence that
     * something was done.
     *
     * @return array{scan: ?array{answer: string, tone: ScanTone, notRegistered: bool, tooEarly: bool}, early: ?array{press: string, words: string}, refusal: ?ShownRefusal, done: ?string}
     */
    public function takeOnce(): array
    {
        $state = $this->state();
        $once = $state['once'];
        $state['once'] = [];
        $this->keep($state);
        $scan = is_array($once['scan'] ?? null) ? $once['scan'] : null;
        $tone = ScanTone::tryFrom((string) ($scan['tone'] ?? ''));
        $early = $once['early'] ?? null;
        $refusal = $once['refusal'] ?? null;

        return [
            'scan' => $scan === null || $tone === null ? null : ['answer' => (string) $scan['answer'], 'tone' => $tone, 'notRegistered' => ($scan['notRegistered'] ?? false) === true, 'tooEarly' => ($scan['tooEarly'] ?? false) === true],
            'early' => is_string($early) ? ['press' => $early, 'words' => $this->tooEarly($early === 'start' ? self::START_ANYWAY : self::CHECK_IN_ANYWAY)] : null,
            'refusal' => is_string($refusal) ? new ShownRefusal(RefusalCode::IdentityCheckNeeded->value, $refusal) : null,
            'done' => is_string($once['done'] ?? null) ? $once['done'] : null,
        ];
    }

    /**
     * Check a person in: too early until the meeting is confirmed, which the confirm box does; a person who
     * has not signed the waiver arrives and waits on it.
     *
     * @param  string  $id  The person.
     * @param  bool  $confirming  Whether the confirm box sent it.
     */
    public function checkIn(string $id, bool $confirming): void
    {
        $state = $this->pressed();
        if (! $state['early'] && ! $confirming) {
            $state['once']['early'] = 'checkIn.'.$id;
            $this->keep($state);

            return;
        }
        $state['early'] = true;
        $this->keep($this->arrive($state, $id));
    }

    /**
     * Undo a check-in, or an arrival that waits on the waiver.
     *
     * @param  string  $id  The person.
     */
    public function removeCheckIn(string $id): void
    {
        $this->mark($id, ['in' => null, 'arrived' => false, 'late' => false, 'leftEarly' => false, 'guestsPresent' => null]);
    }

    /**
     * Set or clear Late or Left early, or change how many guests came, on a person checked in: each field
     * the form sent, a guest count held to the guests they bring.
     *
     * @param  string  $id  The person.
     * @param  ?bool  $late  Late; null where the form did not send it.
     * @param  ?bool  $leftEarly  Left early; null where the form did not send it.
     * @param  ?int  $guestsPresent  How many guests came; null where the form did not send it.
     */
    public function changeCheckIn(string $id, ?bool $late, ?bool $leftEarly, ?int $guestsPresent): void
    {
        $marks = array_filter(['late' => $late, 'leftEarly' => $leftEarly, 'guestsPresent' => $guestsPresent === null ? null : max(0, min(self::PEOPLE[$id]['guests'], $guestsPresent))], static fn (bool|int|null $value): bool => $value !== null);
        $this->mark($id, $marks);
    }

    /**
     * Mark a person a no-show, or clear the mark.
     *
     * @param  string  $id  The person.
     * @param  bool  $set  Whether to set it.
     */
    public function noShow(string $id, bool $set): void
    {
        $this->mark($id, ['noShow' => $set]);
    }

    /**
     * Mark a person completed, or clear the mark. A person not checked in is not marked, as the row draws
     * the button disabled.
     *
     * @param  string  $id  The person.
     * @param  bool  $set  Whether to set it.
     */
    public function completed(string $id, bool $set): void
    {
        $state = $this->state();
        $checkedIn = is_int($state['people'][$id]['in'] ?? null);
        $this->mark($id, ['completed' => $set && $checkedIn]);
    }

    /**
     * Record a person's ID check.
     *
     * @param  string  $id  The person.
     */
    public function checkIdentity(string $id): void
    {
        $this->mark($id, ['idChecked' => true]);
    }

    /**
     * A press of Scan a code: too early until the meeting is confirmed, and then the next answer. The scan
     * panel's Check in under an answer too early confirms the meeting alone, and asks for the code again.
     *
     * @param  bool  $confirming  Whether the panel's Check in sent it.
     */
    public function scan(bool $confirming): void
    {
        $state = $this->pressed();
        if ($confirming) {
            $state['early'] = true;
            $state['once']['scan'] = ['answer' => RosterActions::SCAN_AGAIN, 'tone' => ScanTone::Warning->value];
        } elseif (! $state['early']) {
            $state['once']['scan'] = ['answer' => $this->tooEarly(self::CHECK_IN_ANYWAY), 'tone' => ScanTone::Warning->value, 'tooEarly' => true];
        } else {
            [$state, $answer] = $this->answer($state, self::SCANS[$state['scans'] % count(self::SCANS)]);
            $state['scans']++;
            $state['once']['scan'] = $answer;
        }
        $this->keep($state);
    }

    /**
     * Start class: too early until the meeting is confirmed, and then the time it was pressed.
     *
     * @param  bool  $confirming  Whether the confirm box sent it.
     */
    public function start(bool $confirming): void
    {
        $state = $this->pressed();
        if (! $state['early'] && ! $confirming) {
            $state['once']['early'] = 'start';
        } else {
            $state['early'] = true;
            $state['started'] ??= $this->now()->getTimestamp();
        }
        $this->keep($state);
    }

    /**
     * Add a walk-in, or New code: the code panel open with a code of words.
     */
    public function makeWalkIn(): void
    {
        $state = $this->state();
        $state['walkIn'] = CodePanelState::Open->value;
        $this->keep($state);
    }

    /**
     * Close: the code panel is not drawn.
     */
    public function closeWalkIn(): void
    {
        $state = $this->state();
        $state['walkIn'] = null;
        $this->keep($state);
    }

    /**
     * Submit attendance and end class: refused while a person marked completed has no ID check, in the
     * server's words; otherwise the state is cleared, and the list says so once.
     *
     * @return bool Whether it was taken.
     */
    public function submit(): bool
    {
        $state = $this->pressed();
        $unchecked = array_filter($this->lines(), static fn (RosterLine $line): bool => $line->completed && $line->identityChecked !== true);
        if ($unchecked !== []) {
            $state['once']['refusal'] = count($unchecked) === 1 ? self::ID_CHECK_NEEDED : self::ID_CHECKS_NEEDED;
            $this->keep($state);

            return false;
        }
        $this->session->put(self::SESSION, ['done' => true]);

        return true;
    }

    /**
     * Whether practice attendance was just submitted, said once: the mark is taken.
     */
    public function takeDone(): bool
    {
        $kept = $this->session->get(self::SESSION);
        if (! is_array($kept) || ($kept['done'] ?? false) !== true) {
            return false;
        }
        $this->session->forget(self::SESSION);

        return true;
    }

    /**
     * Ask to move or Ask to cancel: the request waits, with its reason.
     *
     * @param  EventChangeRequestType  $type  Move or cancel.
     * @param  string  $reason  The reason given.
     * @param  string  $done  What the card says once it is sent.
     */
    public function request(EventChangeRequestType $type, string $reason, string $done): void
    {
        $state = $this->pressed();
        $state['pending'] = ['type' => $type->value, 'reason' => $reason, 'asked' => $this->now()->getTimestamp()];
        $state['once']['done'] = $done;
        $this->keep($state);
    }

    /**
     * Withdraw the request that waits.
     *
     * @param  string  $done  What the card says once it is withdrawn.
     */
    public function withdraw(string $done): void
    {
        $state = $this->pressed();
        $state['pending'] = null;
        $state['once']['done'] = $done;
        $this->keep($state);
    }

    /**
     * Start over: everything pressed is forgotten, and the class is two hours from the next opening.
     */
    public function startOver(): void
    {
        $this->session->forget(self::SESSION);
    }

    /**
     * The words of a press too early, as the server writes them: the meeting's day and time and the question.
     *
     * @param  string  $question  The question.
     */
    private function tooEarly(string $question): string
    {
        $starts = $this->startsAt()->setTimezone($this->organization->zone());

        return sprintf(self::TOO_EARLY, $starts->format('l, F j'), $starts->format('g:i a'), $question);
    }

    /**
     * When the meeting starts: two hours after the card was first opened since Start over.
     */
    private function startsAt(): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@'.$this->state()['opened']))->modify(self::HOURS);
    }

    /**
     * One answer of a scan, and the state it leaves: the first and the third change their rows.
     *
     * @param  array<string, mixed>  $state  The state.
     * @param  string  $which  Which answer.
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private function answer(array $state, string $which): array
    {
        $zone = $this->organization->zone();
        $sample = self::PEOPLE['sample']['name'];
        if ($which === 'checkedIn') {
            $state = $this->arrive($state, 'sample');
            [$words, $tone] = RosterActions::acceptedLine($sample, false);

            return [$state, ['answer' => $words, 'tone' => $tone->value]];
        }
        if ($which === 'waiver') {
            $state = $this->arrive($state, 'noWaiver');
            [$words, $tone] = RosterActions::acceptedLine(self::PEOPLE['noWaiver']['name'], true);

            return [$state, ['answer' => $words, 'tone' => $tone->value]];
        }
        $in = $state['people']['sample']['in'] ?? null;
        $answer = match ($which) {
            'already' => ['answer' => RosterActions::alreadyLine($sample, new \DateTimeImmutable('@'.(is_int($in) ? $in : $this->now()->getTimestamp())), $zone), 'tone' => ScanTone::Warning->value],
            'otherClass' => ['answer' => sprintf(self::OTHER_CLASS, $this->now()->setTimezone($zone)->modify('+1 day')->format('l, F j')), 'tone' => ScanTone::Refused->value],
            'canceled' => ['answer' => self::CANCELED, 'tone' => ScanTone::Refused->value],
            'notRegistered' => ['answer' => self::NOT_REGISTERED, 'tone' => ScanTone::Refused->value, 'notRegistered' => true],
            default => ['answer' => self::UNKNOWN, 'tone' => ScanTone::Refused->value],
        };

        return [$state, $answer];
    }

    /**
     * A person arrives: checked in now, with all their guests, or waiting on the waiver they have not
     * signed; a no-show mark is cleared. A person checked in already keeps their time.
     *
     * @param  array<string, mixed>  $state  The state.
     * @param  string  $id  The person.
     * @return array<string, mixed>
     */
    private function arrive(array $state, string $id): array
    {
        $marks = is_array($state['people'][$id] ?? null) ? $state['people'][$id] : [];
        if (self::PEOPLE[$id]['waiver']) {
            $marks['in'] ??= $this->now()->getTimestamp();
            $marks['guestsPresent'] ??= self::PEOPLE[$id]['guests'];
        } else {
            $marks['arrived'] = true;
        }
        $marks['noShow'] = false;
        $state['people'][$id] = $marks;

        return $state;
    }

    /**
     * Change some of a person's marks, as a press on the card.
     *
     * @param  string  $id  The person.
     * @param  array<string, bool|int|null>  $marks  The marks to change.
     */
    private function mark(string $id, array $marks): void
    {
        $state = $this->pressed();
        $state['people'][$id] = [...(is_array($state['people'][$id] ?? null) ? $state['people'][$id] : []), ...$marks];
        $this->keep($state);
    }

    /**
     * The state after a press on the card other than the walk-in's own: the code panel moves one step,
     * since nobody scans a practice code. An open code is paid for, and the person paying is then on the
     * roster; once they are, a code made after runs out. A panel that said so is then not drawn.
     *
     * @return array<string, mixed>
     */
    private function pressed(): array
    {
        $state = $this->state();
        $state['walkIn'] = match (CodePanelState::tryFrom($state['walkIn'] ?? '')) {
            CodePanelState::Open => $state['joined'] ? CodePanelState::Ended->value : CodePanelState::Paying->value,
            CodePanelState::Paying => CodePanelState::Used->value,
            default => null,
        };
        if ($state['walkIn'] === CodePanelState::Used->value) {
            $state['joined'] = true;
        }

        return $state;
    }

    /**
     * What was pressed, with the moment the card was first opened since Start over, which is now where it
     * was not opened yet.
     *
     * @return array{opened: int, early: bool, started: ?int, people: array<string, array<string, mixed>>, walkIn: ?string, joined: bool, scans: int, once: array<string, mixed>, pending: ?array<string, mixed>}
     */
    private function state(): array
    {
        $kept = $this->session->get(self::SESSION);
        $kept = is_array($kept) && is_int($kept['opened'] ?? null) ? $kept : [];
        $state = [
            'opened' => is_int($kept['opened'] ?? null) ? $kept['opened'] : $this->now()->getTimestamp(),
            'early' => ($kept['early'] ?? false) === true,
            'started' => is_int($kept['started'] ?? null) ? $kept['started'] : null,
            'people' => is_array($kept['people'] ?? null) ? $kept['people'] : [],
            'walkIn' => is_string($kept['walkIn'] ?? null) ? $kept['walkIn'] : null,
            'joined' => ($kept['joined'] ?? false) === true,
            'scans' => is_int($kept['scans'] ?? null) ? $kept['scans'] : 0,
            'once' => is_array($kept['once'] ?? null) ? $kept['once'] : [],
            'pending' => is_array($kept['pending'] ?? null) ? $kept['pending'] : null,
        ];
        if ($kept === []) {
            $this->keep($state);
        }

        return $state;
    }

    /**
     * Keep the state.
     *
     * @param  array<string, mixed>  $state  The state.
     */
    private function keep(array $state): void
    {
        $this->session->put(self::SESSION, $state);
    }

    /**
     * Now.
     */
    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
