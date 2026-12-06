<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\AgreementSigner;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\CheckInToSign;
use App\ApiClient\EventAudience;
use App\ApiClient\EventChangeRequestType;
use App\ApiClient\Reference;
use App\ApiClient\WhoCanCome;
use App\Enums\CodePanelState;
use App\Enums\ScanTone;
use App\Services\Admin\OrganizationTime;
use App\Services\Events\RosterActions;
use App\Support\Events\RosterLine;
use App\Support\Portal\TeachingCardTour;
use Illuminate\Contracts\Session\Session;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The practice class on the page of classes (docs/design.md POR-21, POR-12): a class of made-up people that
 * the real card's view draws, where every control can be pressed and nothing is saved, charged or sent.
 * It calls no operation of the API. What was pressed is one key of the frontend's session,
 * {@see self::SESSION}, until Start over or sign-out; submitting attendance draws the card as submitted,
 * and the list then says so once and forgets the class, which starts again from the beginning.
 *
 * The class is "Practice class": one meeting, today, which started minutes before the card was first
 * opened since Start over, so Start class, Mark completed and Submit attendance are each offered as a real
 * class offers them, and can be tried in that order. It is timed and grants one certification. Its people
 * are each named for the case they start in, and Walk-in Person joins by the event walk-in. Person yet to
 * sign has the practice's own document left, {@see self::AGREEMENT}, and arrives and waits to sign it; Show
 * code to sign draws the code panel with a code of words, Email the
 * link on their sheet sets the line of their row and sends nothing, and on their sheet, and on the
 * practice class alone, a press stands for them signing it on their phone, and they are then checked in,
 * the code panel saying so. A scan reads no code: each press gives the
 * next answer of {@see self::SCANS}, then round again. Nobody scans a practice code, so each other press on
 * the card moves the code panel one step: paying, then Walk-in Person on the roster; a code made after that
 * runs out.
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

    /** What the code to sign holds: words, and no address. */
    public const string SIGNING_CODE = 'Practice code to sign';

    /** The title of the practice's own document, which Person yet to sign has left to sign. */
    public const string AGREEMENT = 'Shop safety agreement';

    /** The id of the practice's own document. */
    public const string AGREEMENT_ID = 'practiceAgreement';

    /** The address on record, in part, the practice link would go to. */
    public const string ADDRESS_HINT = 'p•••@e•••.com';

    /** The sentence the list says once practice attendance is submitted. */
    public const string DONE = 'Practice attendance submitted. Nothing was saved.';

    /** The banner at the top of the practice card. */
    public const string BANNER = 'Practice class. These people are made up, and nothing here is saved, charged or sent.';

    /** The id the class and its meeting are given. */
    public const string ID = 'practice';

    /** The person who joins by the walk-in. */
    public const string WALK_IN = 'walkIn';

    /** The pattern of a person's id in an address. */
    public const string PERSON_PATTERN = 'sample|guests|notSigned|walkIn';

    /** The person who has the practice's own document left to sign. */
    public const string NOT_SIGNED = 'notSigned';

    /**
     * The people, in the roster's order, by name: each one's name, the guests they bring and whether they
     * have nothing left to sign as they start.
     */
    private const array PEOPLE = [
        'guests' => ['name' => 'Person with guests', 'guests' => 3, 'signed' => true],
        self::NOT_SIGNED => ['name' => 'Person yet to sign', 'guests' => 0, 'signed' => false],
        'sample' => ['name' => 'Sample Person', 'guests' => 0, 'signed' => true],
        self::WALK_IN => ['name' => 'Walk-in Person', 'guests' => 0, 'signed' => true],
    ];

    /** The answers a scan gives, in order, then round again. */
    private const array SCANS = ['checkedIn', 'already', 'waiting', 'otherClass', 'canceled', 'notRegistered', 'unknown'];

    /** The server's words for a pass of another class (CheckInScans), with the made-up class's title and day. */
    private const string OTHER_CLASS = 'This pass is for another class, Sample Class, on %s.';

    /** The server's words for a registration canceled (CheckIns). */
    private const string CANCELED = 'That registration was canceled.';

    /** The server's words for a person not registered (CheckInScans). */
    private const string NOT_REGISTERED = 'This person is not registered for this class.';

    /** The server's words for a code not known (CheckInScans). */
    private const string UNKNOWN = 'This code is not known. Ask the person to show their badge or their pass again.';

    /** How long before the card is first opened the meeting started. */
    private const string STARTED = '-10 minutes';

    /** How long the meeting lasts. */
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
     * Refuse the practice class to a person to whom teaching is not offered, as a page that is not there.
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
     * The person, where they are on the practice class's roster, refused as a page that is not there where
     * they are not, or where teaching is not offered to the person asking.
     *
     * @param  string  $person  The person.
     *
     * @throws NotFoundHttpException For a person not on the roster, or a person to whom teaching is not offered.
     */
    public function onRoster(string $person): string
    {
        $this->ensureOffered();
        if ($this->nameOf($person) === null) {
            throw new NotFoundHttpException('The practice class has no such person.');
        }

        return $person;
    }

    /**
     * The class, as the card draws it: its one meeting, the people registered and their guests, its one
     * certification, and when its attendance was submitted.
     */
    public function event(): CalendarEvent
    {
        $meeting = $this->meeting();
        $lines = $this->lines();

        return new CalendarEvent(
            id: self::ID, etag: self::practiceTag('event'), title: self::TITLE, whoCanCome: new WhoCanCome(EventAudience::Everyone, []), meetings: [$meeting], whole: true,
            cancellation: null, forWhom: null, description: null, type: null, course: null, categories: null, place: null, registration: null,
            seats: null, pricingLevels: null, priceFor: null, lowestPrice: null, severalPricingLevels: null, checkoutUse: null, savesMethod: null, asks: null, agreementsAsked: true, pricingLevelChangeHoursBefore: null, keepsMaterialsFee: null, agreements: null, dateOfBirthAsked: null, over: false, started: false, move: null, terms: null,
            yours: null, note: null, guestLimit: null, requiredCertifications: null, grantedCertifications: [new Reference(self::ID, self::practiceTag('certification'), self::CERTIFICATION)], waitlistMode: null, instructors: null,
            registeredCount: count($lines), registeredGuestCount: array_sum(array_map(static fn (RosterLine $line): int => $line->guests, $lines)), rosterType: 'standard',
            attendanceSubmittedAt: $this->submittedAt(), maySubmitAttendance: null, teachingClosedAt: null, pendingChangeRequest: null, picture: null, documents: null, links: null, inRun: null,
            state: null, private: null, onlineLink: null, lengthSeconds: null, recordedAt: null, createdAt: null, publishedAt: null, firstOfRunId: null, runEndsOn: null, recurrence: null,
            access: null, waitlistModeOwn: null, instructorsNotCertified: null, mayTakeAttendance: null, payArrangement: null, listings: null, ranges: null, taxClasses: null, itemIds: null, included: null, includable: null, includeWaiting: null,
        );
    }

    /**
     * The one meeting: started minutes before the card was first opened since Start over, for two hours,
     * with the people checked in and their guests there.
     */
    public function meeting(): CalendarMeeting
    {
        $starts = $this->startsAt();
        $lines = array_filter($this->lines(), static fn (RosterLine $line): bool => $line->checkedInAt !== null);

        return new CalendarMeeting(
            self::ID, self::practiceTag('meeting'), $starts, $starts->modify(self::HOURS), $starts->setTimezone($this->organization->zone())->format('Y-m-d'),
            count($lines), count(array_filter($this->lines(), static fn (RosterLine $line): bool => $line->noShow)),
            array_sum(array_map(static fn (RosterLine $line): int => $line->guestsPresent ?? 0, $lines)),
            null,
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
            $signed = $person['signed'] || ($marks['signed'] ?? false) === true;
            $checkedIn = is_int($in) ? (new \DateTimeImmutable('@'.$in)) : null;
            $completed = ($marks['completed'] ?? false) === true;
            $lines[] = new RosterLine(
                registrationId: $id, name: $person['name'], guests: $person['guests'], signed: $signed, hasPhoto: false,
                checkInId: $checkedIn !== null || ($marks['arrived'] ?? false) === true ? $id : null, checkedInAt: $checkedIn,
                late: ($marks['late'] ?? false) === true, leftEarly: ($marks['leftEarly'] ?? false) === true, noShow: ($marks['noShow'] ?? false) === true,
                completed: $completed, attended: $checkedIn !== null, arrived: ($marks['arrived'] ?? false) === true,
                earned: $completed ? [self::CERTIFICATION] : [], guestsPresent: $checkedIn !== null ? ($marks['guestsPresent'] ?? $person['guests']) : null,
                emailHint: $signed ? null : self::ADDRESS_HINT,
                toSign: $signed ? [] : [new CheckInToSign(self::AGREEMENT_ID, self::AGREEMENT, [AgreementSigner::Person], [AgreementSigner::Person])],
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
     * When practice attendance was submitted; null while it was not.
     */
    public function submittedAt(): ?\DateTimeImmutable
    {
        $submitted = $this->state()['submitted'];

        return $submitted === null ? null : new \DateTimeImmutable('@'.$submitted);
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
     * names of the people on the roster for a code used, and the words its code holds while it is open.
     *
     * @return array{panel: ?array{state: CodePanelState, names: list<string>, address: ?string}, paying: int}
     */
    public function walkIn(): array
    {
        $state = $this->state();
        $stage = CodePanelState::tryFrom($state['walkIn'] ?? '');

        return [
            'panel' => $stage === null ? null : ['state' => $stage, 'names' => $stage === CodePanelState::Used ? [self::PEOPLE[self::WALK_IN]['name']] : [], 'address' => $stage === CodePanelState::Open ? self::CODE : null],
            'paying' => $stage === CodePanelState::Paying ? 1 : 0,
        ];
    }

    /**
     * The code panel of the code to sign: null where none is drawn, and otherwise its state, the name it is
     * for, the words its code holds while it is open, its minutes, and the document it asks.
     *
     * @return ?array{state: CodePanelState, name: string, address: ?string, minutes: int, documentId: string, title: string}
     */
    public function signingCode(): ?array
    {
        $stage = CodePanelState::tryFrom($this->state()['signing'] ?? '');

        return $stage === null ? null : [
            'state' => $stage, 'name' => self::PEOPLE[self::NOT_SIGNED]['name'],
            'address' => $stage === CodePanelState::Open ? self::SIGNING_CODE : null, 'minutes' => 10,
            'documentId' => self::AGREEMENT_ID, 'title' => self::AGREEMENT,
        ];
    }

    /**
     * The line of a waiting row once the practice link was sent: to the address on record, or to the one
     * typed, at the time it was pressed; null where none was sent.
     *
     * @param  string  $id  The person.
     */
    public function sentLine(string $id): ?string
    {
        $sent = $this->state()['people'][$id]['sent'] ?? null;
        if (! is_array($sent) || ! is_int($sent['at'] ?? null)) {
            return null;
        }

        return TeachingSignatureRequests::sentLine(self::ADDRESS_HINT, ($sent['typed'] ?? false) === true,
            (new \DateTimeImmutable('@'.$sent['at']))->setTimezone($this->organization->zone())->format('g:i'));
    }

    /**
     * Show code to sign, or New code, for a person waiting to sign: the code panel open with a code
     * of words.
     *
     * @param  string  $id  The person.
     */
    public function showSigningCode(string $id): void
    {
        $state = $this->pressed();
        if ($this->waits($state, $id)) {
            $state['signing'] = CodePanelState::Open->value;
        }
        $this->keep($state);
    }

    /**
     * Close of the code to sign: its panel is not drawn.
     */
    public function closeSigningCode(): void
    {
        $state = $this->state();
        $state['signing'] = null;
        $this->keep($state);
    }

    /**
     * Send of Email the link, for a person waiting to sign: nothing is sent; their row says where
     * it went and when, and the card says it was sent.
     *
     * @param  string  $id  The person.
     * @param  bool  $typed  Whether an address was typed in place of the one on record.
     */
    public function sendLink(string $id, bool $typed): void
    {
        $state = $this->pressed();
        if ($this->waits($state, $id)) {
            $state['people'][$id]['sent'] = ['typed' => $typed, 'at' => $this->now()->getTimestamp()];
            $state['once']['done'] = TeachingSignatureRequests::SENT;
        }
        $this->keep($state);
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
     * the sentence that something was done, and whether the guided tour starts now.
     *
     * @return array{scan: ?array{answer: string, tone: ScanTone, notRegistered: bool, tooEarly: bool}, done: ?string, tour: bool}
     */
    public function takeOnce(): array
    {
        $state = $this->state();
        $once = $state['once'];
        $state['once'] = [];
        $this->keep($state);
        $scan = is_array($once['scan'] ?? null) ? $once['scan'] : null;
        $tone = ScanTone::tryFrom((string) ($scan['tone'] ?? ''));

        return [
            'scan' => $scan === null || $tone === null ? null : ['answer' => (string) $scan['answer'], 'tone' => $tone, 'notRegistered' => ($scan['notRegistered'] ?? false) === true, 'tooEarly' => false],
            'done' => is_string($once['done'] ?? null) ? $once['done'] : null,
            'tour' => ($once['tour'] ?? false) === true,
        ];
    }

    /**
     * Take the tour ({@see TeachingCardTour}): the class put in the one state in which every control the
     * tour lights is on the card at once, the tour to start as the card is next drawn. The meeting started minutes ago and Start class is not pressed; the scan panel shows the
     * answer that the person is not registered, with its Add a walk-in; the walk-in's code is open; Person
     * with guests is here with all their guests, and may be marked completed; Person yet to sign
     * arrived and waits to sign; Sample Person is not here yet. What was pressed before is forgotten, and the
     * next scan gives the first answer.
     */
    public function prepareTour(): void
    {
        $now = $this->now()->getTimestamp();
        $this->keep([
            'opened' => $now, 'started' => null, 'submitted' => null, 'ended' => null,
            'people' => [
                'guests' => ['in' => $now, 'guestsPresent' => self::PEOPLE['guests']['guests']],
                self::NOT_SIGNED => ['arrived' => true],
            ],
            'walkIn' => CodePanelState::Open->value, 'signing' => null, 'joined' => false, 'scans' => 0,
            'once' => ['scan' => ['answer' => self::NOT_REGISTERED, 'tone' => ScanTone::Refused->value, 'notRegistered' => true], 'tour' => true],
            'pending' => null,
        ]);
    }

    /**
     * Check a person in, and say so as the real card does; a person with something left to sign arrives
     * and waits to sign it.
     *
     * @param  string  $id  The person.
     */
    public function checkIn(string $id): void
    {
        $state = $this->arrive($this->pressed(), $id);
        $state['once']['done'] = RosterActions::acceptedLine(self::PEOPLE[$id]['name'], $this->left($state, $id))[0];
        $this->keep($state);
    }

    /**
     * Stand for a person signing on their phone what they have left: they are signed, and where they
     * arrived and waited to sign, checked in now with all their guests, as the server checks them in once they sign, and
     * the card says so as Check in does.
     *
     * @param  string  $id  The person.
     */
    public function sign(string $id): void
    {
        $state = $this->pressed();
        $marks = is_array($state['people'][$id] ?? null) ? $state['people'][$id] : [];
        $marks['signed'] = true;
        $state['people'][$id] = $marks;
        if (($marks['arrived'] ?? false) === true) {
            $state['people'][$id]['arrived'] = false;
            $state = $this->arrive($state, $id);
            if ($id === self::NOT_SIGNED && $state['signing'] === CodePanelState::Open->value) {
                $state['signing'] = CodePanelState::Used->value;
            }
            $state['once']['done'] = RosterActions::acceptedLine(self::PEOPLE[$id]['name'], [])[0];
        }
        $this->keep($state);
    }

    /**
     * Undo a check-in, or an arrival that waits to sign.
     *
     * @param  string  $id  The person.
     */
    public function removeCheckIn(string $id): void
    {
        $state = $this->pressed();
        $state['people'][$id] = [...(is_array($state['people'][$id] ?? null) ? $state['people'][$id] : []), 'in' => null, 'arrived' => false, 'late' => false, 'leftEarly' => false, 'guestsPresent' => null];
        if ($id === self::NOT_SIGNED && $state['signing'] === CodePanelState::Open->value) {
            $state['signing'] = CodePanelState::Ended->value;
        }
        $state['once']['done'] = RosterActions::UNDONE;
        $this->keep($state);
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
        $name = self::PEOPLE[$id]['name'];
        $this->mark($id, $marks, match (true) {
            $late !== null => RosterActions::markedLine($name, RosterActions::MARK_LATE, $late),
            $leftEarly !== null => RosterActions::markedLine($name, RosterActions::MARK_LEFT_EARLY, $leftEarly),
            default => null,
        });
    }

    /**
     * Mark a person a no-show, or clear the mark.
     *
     * @param  string  $id  The person.
     * @param  bool  $set  Whether to set it.
     */
    public function noShow(string $id, bool $set): void
    {
        $this->mark($id, ['noShow' => $set], RosterActions::markedLine(self::PEOPLE[$id]['name'], RosterActions::MARK_NO_SHOW, $set));
    }

    /**
     * Mark a person completed, or clear the mark. A person not checked in is not marked, as the row offers
     * Mark completed only to a person here.
     *
     * @param  string  $id  The person.
     * @param  bool  $set  Whether to set it.
     */
    public function completed(string $id, bool $set): void
    {
        $state = $this->state();
        $checkedIn = is_int($state['people'][$id]['in'] ?? null);
        $this->mark($id, ['completed' => $set && $checkedIn], $checkedIn ? RosterActions::markedLine(self::PEOPLE[$id]['name'], RosterActions::MARK_COMPLETED, $set) : null);
    }

    /**
     * A press of Scan a code: the next answer.
     */
    public function scan(): void
    {
        $state = $this->pressed();
        [$state, $answer] = $this->answer($state, self::SCANS[$state['scans'] % count(self::SCANS)]);
        $state['scans']++;
        $state['once']['scan'] = $answer;
        $this->keep($state);
    }

    /**
     * Start class: the time it was pressed, and the card says so as a real class's does.
     */
    public function start(): void
    {
        $state = $this->pressed();
        $state['started'] ??= $this->now()->getTimestamp();
        $state['once']['done'] = TeachingTime::STARTED;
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
     * Submit attendance and end class: the card is drawn as submitted, with the times, and the code panel
     * is no longer drawn.
     */
    public function submit(): void
    {
        $state = $this->pressed();
        $now = $this->now()->getTimestamp();
        $state['submitted'] ??= $now;
        $state['ended'] ??= $now;
        $state['walkIn'] = null;
        $state['signing'] = null;
        $state['once']['done'] = RosterActions::SUBMITTED;
        $this->keep($state);
    }

    /**
     * When the class was ended, by submitting its attendance; null while it was not.
     */
    public function endedAt(): ?\DateTimeImmutable
    {
        $ended = $this->state()['ended'];

        return $ended === null ? null : new \DateTimeImmutable('@'.$ended);
    }

    /**
     * Whether practice attendance was submitted, said once by the list: the class is then forgotten, and
     * starts again from the beginning.
     */
    public function takeDone(): bool
    {
        $kept = $this->session->get(self::SESSION);
        if (! is_array($kept) || ! is_int($kept['submitted'] ?? null)) {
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
     * When the meeting started: minutes before the card was first opened since Start over.
     */
    private function startsAt(): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@'.$this->state()['opened']))->modify(self::STARTED);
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
            [$words, $tone] = RosterActions::acceptedLine($sample, []);

            return [$state, ['answer' => $words, 'tone' => $tone->value]];
        }
        if ($which === 'waiting') {
            $state = $this->arrive($state, self::NOT_SIGNED);
            [$words, $tone] = RosterActions::acceptedLine(self::PEOPLE[self::NOT_SIGNED]['name'], $this->left($state, self::NOT_SIGNED));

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
     * A person arrives: checked in now, with all their guests, or waiting to sign what they have left; a
     * no-show mark is cleared. A person checked in already keeps their time.
     *
     * @param  array<string, mixed>  $state  The state.
     * @param  string  $id  The person.
     * @return array<string, mixed>
     */
    private function arrive(array $state, string $id): array
    {
        $marks = is_array($state['people'][$id] ?? null) ? $state['people'][$id] : [];
        if ($this->signed($state, $id)) {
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
     * Whether a person has nothing left to sign: as they start, or by the practice press that stands for
     * them signing.
     *
     * @param  array<string, mixed>  $state  The state.
     * @param  string  $id  The person.
     */
    private function signed(array $state, string $id): bool
    {
        return self::PEOPLE[$id]['signed'] || ($state['people'][$id]['signed'] ?? false) === true;
    }

    /**
     * What a person has left to sign, by title: the practice's own document until they sign it.
     *
     * @param  array<string, mixed>  $state  The state.
     * @param  string  $id  The person.
     * @return list<string>
     */
    private function left(array $state, string $id): array
    {
        return $this->signed($state, $id) ? [] : [self::AGREEMENT];
    }

    /**
     * Whether a person arrived and waits to sign what they have left.
     *
     * @param  array<string, mixed>  $state  The state.
     * @param  string  $id  The person.
     */
    private function waits(array $state, string $id): bool
    {
        return ($state['people'][$id]['arrived'] ?? false) === true && ! is_int($state['people'][$id]['in'] ?? null) && ! $this->signed($state, $id);
    }

    /**
     * Change some of a person's marks, as a press on the card, and say what was marked as the real card
     * does.
     *
     * @param  string  $id  The person.
     * @param  array<string, bool|int|null>  $marks  The marks to change.
     * @param  ?string  $done  What the card says once they are changed; null for nothing.
     */
    private function mark(string $id, array $marks, ?string $done = null): void
    {
        $state = $this->pressed();
        $state['people'][$id] = [...(is_array($state['people'][$id] ?? null) ? $state['people'][$id] : []), ...$marks];
        if ($done !== null) {
            $state['once']['done'] = $done;
        }
        $this->keep($state);
    }

    /**
     * The state after a press on the card other than the walk-in's own: the code panel moves one step,
     * since nobody scans a practice code. An open code is paid for, and the person paying is then on the
     * roster; once they are, a code made after runs out. A panel that said so is then not drawn, nor the
     * panel of a code to sign that said it was signed or ended.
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
        if ($state['signing'] !== CodePanelState::Open->value) {
            $state['signing'] = null;
        }

        return $state;
    }

    /**
     * What was pressed, with the moment the card was first opened since Start over, which is now where it
     * was not opened yet.
     *
     * @return array{opened: int, started: ?int, submitted: ?int, ended: ?int, people: array<string, array<string, mixed>>, walkIn: ?string, signing: ?string, joined: bool, scans: int, once: array<string, mixed>, pending: ?array<string, mixed>}
     */
    private function state(): array
    {
        $kept = $this->session->get(self::SESSION);
        $kept = is_array($kept) && is_int($kept['opened'] ?? null) ? $kept : [];
        $state = [
            'opened' => is_int($kept['opened'] ?? null) ? $kept['opened'] : $this->now()->getTimestamp(),
            'started' => is_int($kept['started'] ?? null) ? $kept['started'] : null,
            'submitted' => is_int($kept['submitted'] ?? null) ? $kept['submitted'] : null,
            'ended' => is_int($kept['ended'] ?? null) ? $kept['ended'] : null,
            'people' => is_array($kept['people'] ?? null) ? $kept['people'] : [],
            'walkIn' => is_string($kept['walkIn'] ?? null) ? $kept['walkIn'] : null,
            'signing' => is_string($kept['signing'] ?? null) ? $kept['signing'] : null,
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

    /**
     * The version tag of a record of the practice class, as every record the API answers carries one: an
     * HTTP entity-tag made from what the record is, its quotes included.
     *
     * @param  string  $record  Which record of the practice class.
     */
    private static function practiceTag(string $record): string
    {
        return '"r'.substr(hash('sha256', self::ID.' '.$record), 0, 32).'"';
    }
}
