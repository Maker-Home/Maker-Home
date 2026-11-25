<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarInstructor;
use App\ApiClient\EventWalkInCode;
use App\ApiClient\EventWalkInCodeRegistration;
use App\ApiClient\EventWalkInCodeStatus;
use App\ApiClient\Refusal;
use App\Enums\CodePanelState;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * The event walk-in on a class's card (docs/design.md EVT-40, POR-12, SEC-18, SEC-19): Add a walk-in,
 * which makes an event walk-in code (`createEventWalkInCode`) and comes back to the card, the kit's code
 * panel for the newest code this person made for the event, read from the event's codes
 * (`listEventWalkInCodes`), and the count of codes of the event whose person is paying.
 *
 * The code's secret, which the server gives once, is kept in the session store on the frontend's own
 * server, encrypted, under {@see self::SESSION} by the event, and nowhere else: never in an address of the
 * card, a link, a field or the log. The card puts it into the page only inside the address the script
 * draws the QR code from. It is kept while that code is open, with the moment the code runs out beside it,
 * and any read of the keeper past that moment drops it, the list of classes and the card of a class whose
 * attendance is submitted among them ({@see self::dropRunOut()}). It is forgotten sooner once the code is
 * read as anything else, when another code is made, on Close, and with the rest of the session on a
 * sign-out.
 * The code's id, which alone is no credential, is kept beside it until the panel has shown that the code
 * was used or ran out, or is closed, so the panel follows the code after the QR code is gone.
 */
final readonly class TeachingWalkIns
{
    /** The session key the codes are kept under, by their event's id. */
    public const string SESSION = 'teaching.walkInCodes';

    /** The name Add a walk-in is refused under. */
    public const string FORM = 'walkInCode';

    /** The most codes one session keeps at once; the oldest goes first. */
    private const int MOST = 3;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $person  Who is signed in.
     * @param  Session  $session  Where the code is kept.
     * @param  UrlGenerator  $urls  The card's routes and the address a code opens.
     * @param  FormOutcome  $outcome  Back to the card with a refusal, or with the dialog.
     * @param  IdempotencyKeys  $keys  The key Add a walk-in carries.
     * @param  ClockInterface  $clock  Now, against when each code runs out.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $person,
        private Session $session,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private IdempotencyKeys $keys,
        private ClockInterface $clock,
    ) {}

    /**
     * Make a code for the event, keep it, and go back to the card at the meeting.
     *
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting the card shows.
     */
    public function make(Request $request, string $eventId, string $meetingId): RedirectResponse
    {
        $card = $this->card($eventId, $meetingId);
        $code = $this->api->createEventWalkInCode($eventId, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($code instanceof Refusal) {
            return $this->outcome->refused($request, $code, 'createEventWalkInCode', self::FORM, $card);
        }
        if ($code->secret !== null && $code->secret !== '') {
            $this->keep($eventId, $code->id, $code->secret, $code->expiresAt);
        }

        return new RedirectResponse($card, 303);
    }

    /**
     * Drop the secret of every code kept past the moment it runs out, whichever page reads the keeper.
     */
    public function dropRunOut(): void
    {
        $this->kept();
    }

    /**
     * Close the panel: forget the code kept for the event, and go back to the card at the meeting.
     *
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting the card shows.
     */
    public function close(string $eventId, string $meetingId): RedirectResponse
    {
        $this->forget($eventId);

        return new RedirectResponse($this->card($eventId, $meetingId), 303);
    }

    /**
     * What the card draws of the event walk-in: Add a walk-in where the person may make a code, the panel
     * of the code kept where they may, and how many people are paying. The person may make a code as one of the event's
     * instructors who may take its attendance now, while it is not canceled and its attendance is not
     * submitted, which is who the server lets make one.
     *
     * @param  Request  $request  The request, for the key Add a walk-in carries.
     * @param  CalendarEvent  $event  The class.
     * @param  string  $meetingId  The meeting the card shows.
     * @return array{make: ?array{action: string, key: string}, close: string, panel: ?array{state: CodePanelState, names: list<string>, address: ?string}, paying: int, live: bool}
     */
    public function of(Request $request, CalendarEvent $event, string $meetingId): array
    {
        $codes = $this->codes($event->id);
        $mayMake = $this->mayMake($event);
        $panel = $mayMake ? $this->panel($event->id, $codes) : null;
        $paying = self::payingAmong($codes ?? []);
        $state = $panel['state'] ?? null;

        return [
            'make' => $mayMake ? [
                'action' => $this->urls->route('portal.teaching.walkInCodes', ['eventId' => $event->id, 'meetingId' => $meetingId]),
                'key' => $this->keys->forForm($request, self::FORM),
            ] : null,
            'close' => $this->urls->route('portal.teaching.walkInCode.close', ['eventId' => $event->id, 'meetingId' => $meetingId]),
            'panel' => $panel,
            'paying' => $paying,
            'live' => $state === CodePanelState::Open || $state === CodePanelState::Paying || $paying > 0,
        ];
    }

    /**
     * How many people are paying for a seat at the event with one of its codes; none where the codes
     * cannot be read. The admin's attendance page asks it for the box that confirms Submit attendance.
     *
     * @param  string  $eventId  The event.
     */
    public function payingAt(string $eventId): int
    {
        return self::payingAmong($this->codes($eventId) ?? []);
    }

    /**
     * The line above the roster while people are paying.
     *
     * @param  int  $paying  How many are.
     */
    public static function payingLine(int $paying): ?string
    {
        return match (true) {
            $paying < 1 => null,
            $paying === 1 => 'A person is paying.',
            default => $paying.' people are paying.',
        };
    }

    /**
     * Whether the signed-in person may make a code for the event: one of its instructors, who may take
     * its attendance now, while it is not canceled and its attendance is not submitted.
     *
     * @param  CalendarEvent  $event  The class.
     */
    public function mayMake(CalendarEvent $event): bool
    {
        $personId = $this->person->id();
        if ($personId === null || $event->yours?->mayTakeAttendance !== true || $event->attendanceSubmittedAt !== null || $event->cancellation !== null) {
            return false;
        }

        return array_any($event->instructors ?? [], static fn (CalendarInstructor $instructor): bool => $instructor->id === $personId);
    }

    /**
     * How many of some codes a person is paying with.
     *
     * @param  list<EventWalkInCode>  $codes  The codes.
     */
    private static function payingAmong(array $codes): int
    {
        return count(array_filter($codes, static fn (EventWalkInCode $code): bool => $code->status === EventWalkInCodeStatus::Paying));
    }

    /**
     * What the code panel says of a code used, by the names of the people on the roster by it: "Sam Lee is
     * on the roster. Check them in.", "Sam Lee and Ana Lee are on the roster. Check them in.", or, for more,
     * "Sam Lee and 2 more are on the roster. Check them in."; the person's alone where no name is given.
     *
     * @param  list<string>  $names  The names, in the order registered.
     */
    public static function usedWords(array $names): string
    {
        return match (count($names)) {
            0, 1 => trim(($names[0] ?? '').' is on the roster. Check them in.'),
            2 => $names[0].' and '.$names[1].' are on the roster. Check them in.',
            default => $names[0].' and '.(count($names) - 1).' more are on the roster. Check them in.',
        };
    }

    /**
     * The event's codes, newest first; null where they cannot be read.
     *
     * @param  string  $eventId  The class.
     * @return ?list<EventWalkInCode>
     */
    private function codes(string $eventId): ?array
    {
        $list = $this->api->listEventWalkInCodes($eventId);

        return $list instanceof Refusal ? null : $list->items;
    }

    /**
     * The panel of the code kept for the event, where it is the newest this person made: open with the
     * address to draw while its secret is kept, paying, used with the names of the people on the roster by
     * it, a person and the people they registered, or ended. The secret is forgotten once the code is not open, and the code once the panel has said
     * it was used or ran out, or once a newer code of the person's stands in its place. Nothing is
     * forgotten where the codes cannot be read.
     *
     * @param  string  $eventId  The class.
     * @param  ?list<EventWalkInCode>  $codes  The event's codes, newest first; null where they cannot be read.
     * @return ?array{state: CodePanelState, names: list<string>, address: ?string} Null where no panel is drawn.
     */
    private function panel(string $eventId, ?array $codes): ?array
    {
        $kept = $this->kept()[$eventId] ?? null;
        if ($kept === null || $codes === null) {
            return null;
        }
        $personId = $this->person->id();
        $newest = null;
        foreach ($codes as $code) {
            if ($code->createdBy !== null && $code->createdBy->id === $personId) {
                $newest = $code;
                break;
            }
        }
        if ($newest === null || $newest->id !== $kept['id']) {
            $this->forget($eventId);

            return null;
        }

        return match ($newest->status) {
            EventWalkInCodeStatus::Open => $this->open($eventId, $newest->id, $kept['secret']),
            EventWalkInCodeStatus::Paying => $this->paying($eventId, $newest->id),
            EventWalkInCodeStatus::Used => $this->done($eventId, CodePanelState::Used, array_map(static fn (EventWalkInCodeRegistration $registration): string => $registration->person->name, $newest->registrations ?? [])),
            default => $this->done($eventId, CodePanelState::Ended, []),
        };
    }

    /**
     * The open panel, with the address its QR code is drawn from; none where the secret is no longer kept.
     *
     * @param  string  $eventId  The class.
     * @param  string  $codeId  The code.
     * @param  ?string  $secret  Its secret, where it is kept.
     * @return ?array{state: CodePanelState, names: list<string>, address: ?string}
     */
    private function open(string $eventId, string $codeId, #[\SensitiveParameter] ?string $secret): ?array
    {
        if ($secret === null) {
            $this->forget($eventId);

            return null;
        }

        return ['state' => CodePanelState::Open, 'names' => [], 'address' => $this->urls->route('walkIn.land', ['code' => $codeId, 'secret' => $secret])];
    }

    /**
     * The paying panel: the secret is forgotten, the code kept.
     *
     * @param  string  $eventId  The class.
     * @param  string  $codeId  The code.
     * @return array{state: CodePanelState, names: list<string>, address: ?string}
     */
    private function paying(string $eventId, string $codeId): array
    {
        $this->store($eventId, ['id' => $codeId, 'secret' => null, 'expiresAt' => null]);

        return ['state' => CodePanelState::Paying, 'names' => [], 'address' => null];
    }

    /**
     * The panel of a code used or ended, said once: the code is forgotten.
     *
     * @param  string  $eventId  The class.
     * @param  CodePanelState  $state  Used or ended.
     * @param  list<string>  $names  The names of the people on the roster by it, for a code used, in the order registered.
     * @return array{state: CodePanelState, names: list<string>, address: ?string}
     */
    private function done(string $eventId, CodePanelState $state, array $names): array
    {
        $this->forget($eventId);

        return ['state' => $state, 'names' => $names, 'address' => null];
    }

    /**
     * Keep a code just made for its event, in place of one kept before for it.
     *
     * @param  string  $eventId  The class.
     * @param  string  $codeId  The code.
     * @param  string  $secret  Its secret.
     * @param  \DateTimeImmutable  $expiresAt  When the code runs out.
     */
    private function keep(string $eventId, string $codeId, #[\SensitiveParameter] string $secret, \DateTimeImmutable $expiresAt): void
    {
        $this->store($eventId, ['id' => $codeId, 'secret' => $secret, 'expiresAt' => $expiresAt->getTimestamp()]);
    }

    /**
     * Put an entry for an event in place of the one before, last, keeping at most a few.
     *
     * @param  string  $eventId  The class.
     * @param  array{id: string, secret: ?string, expiresAt: ?int}  $entry  The code, and its secret with when it runs out, where it is kept.
     */
    private function store(string $eventId, #[\SensitiveParameter] array $entry): void
    {
        $kept = $this->kept();
        unset($kept[$eventId]);
        $kept[$eventId] = $entry;
        $this->session->put(self::SESSION, array_slice($kept, -self::MOST, null, true));
    }

    /**
     * Forget the code kept for an event.
     *
     * @param  string  $eventId  The class.
     */
    private function forget(string $eventId): void
    {
        $kept = $this->kept();
        if (! isset($kept[$eventId])) {
            return;
        }
        unset($kept[$eventId]);
        if ($kept === []) {
            $this->session->forget(self::SESSION);

            return;
        }
        $this->session->put(self::SESSION, $kept);
    }

    /**
     * Every code kept, by event; what is not of the form kept is left out. A secret kept past the moment its
     * code runs out, or kept with no such moment, is dropped from the session, and the code's id kept.
     *
     * @return array<string, array{id: string, secret: ?string, expiresAt: ?int}>
     */
    private function kept(): array
    {
        $stored = $this->session->get(self::SESSION);
        $now = $this->clock->now()->getTimestamp();
        $kept = [];
        $changed = false;
        foreach (is_array($stored) ? $stored : [] as $eventId => $entry) {
            if (! is_string($eventId) || ! is_array($entry) || ! is_string($entry['id'] ?? null)) {
                $changed = true;

                continue;
            }
            $secret = is_string($entry['secret'] ?? null) ? $entry['secret'] : null;
            $expiresAt = is_int($entry['expiresAt'] ?? null) ? $entry['expiresAt'] : null;
            if ($secret !== null && ($expiresAt === null || $expiresAt <= $now)) {
                $secret = null;
                $changed = true;
            }
            $kept[$eventId] = ['id' => $entry['id'], 'secret' => $secret, 'expiresAt' => $secret === null ? null : $expiresAt];
        }
        if ($changed) {
            $this->session->put(self::SESSION, $kept);
        }

        return $kept;
    }

    /**
     * The card at a meeting.
     *
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting.
     */
    private function card(string $eventId, string $meetingId): string
    {
        return $this->urls->route('portal.teaching.meeting', ['eventId' => $eventId, 'meetingId' => $meetingId]);
    }
}
