<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\Session;
use App\ApiClient\SessionInstructor;
use App\ApiClient\WalkInCode;
use App\ApiClient\WalkInCodeRegistration;
use App\ApiClient\WalkInCodeStatus;
use App\Enums\CodePanelState;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session as SessionStore;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * The session walk-in of a class (docs/design.md EVT-40, POR-12, SEC-18, SEC-19): the card's Walk-in, which
 * opens the walk-in's page in the kit's modal ({@see self::page()}), and the count of codes of the session
 * whose person is paying, which the card says; on the page, the kit's code panel for the newest code this
 * person made for the session, read from the session's codes (`listWalkInCodes`), or a code made as the
 * page opens where none is kept, and New code and Add another walk-in, which make a session walk-in code
 * (`createWalkInCode`) and come back to the page.
 *
 * The code's secret, which the server gives once, is kept in the session store on the frontend's own
 * server, encrypted, under {@see self::SESSION} by the session, and nowhere else: never in an address of the
 * page, a link, a field or the log. The page puts it into the page only inside the address the script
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
    /** The session key the codes are kept under, by their session's id. */
    public const string SESSION = 'teaching.walkInCodes';

    /** The name Add a walk-in is refused under. */
    public const string FORM = 'walkInCode';

    /** The id of the walk-in page's hidden form that New code and Add another walk-in send. */
    public const string NEW_CODE_FORM = 'walkInNewCode';

    /** The id of the walk-in page's hidden form that Close sends. */
    public const string CLOSE_FORM = 'walkInClose';

    /** What the walk-in's page says where the person may not make a code. */
    public const string NOT_OFFERED = 'You can\'t add a walk-in to this class.';

    /** The most codes one session keeps at once; the oldest goes first. */
    private const int MOST = 3;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $person  Who is signed in.
     * @param  SessionStore  $sessionStore  Where the code is kept.
     * @param  UrlGenerator  $urls  The card's routes and the address a code opens.
     * @param  FormOutcome  $outcome  Back to the card with a refusal, or with the dialog.
     * @param  IdempotencyKeys  $keys  The key Add a walk-in carries.
     * @param  ClockInterface  $clock  Now, against when each code runs out.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $person,
        private SessionStore $sessionStore,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private IdempotencyKeys $keys,
        private ClockInterface $clock,
    ) {}

    /**
     * Make a code for the session, keep it, and go back to the walk-in's page, refused or not.
     *
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $sessionId  The class.
     */
    public function make(Request $request, string $sessionId): RedirectResponse
    {
        $page = $this->urls->route('portal.teaching.walkIn', ['sessionId' => $sessionId]);
        $code = $this->api->createWalkInCode($sessionId, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($code instanceof Refusal) {
            return $this->outcome->refused($request, $code, 'createWalkInCode', self::FORM, $page);
        }
        $this->keepMade($sessionId, $code);

        return new RedirectResponse($page, 303);
    }

    /**
     * Drop the secret of every code kept past the moment it runs out, whichever page reads the keeper.
     */
    public function dropRunOut(): void
    {
        $this->kept();
    }

    /**
     * Close the panel: forget the code kept for the session, and go back to the card.
     *
     * @param  string  $sessionId  The class.
     */
    public function close(string $sessionId): RedirectResponse
    {
        $this->forget($sessionId);

        return new RedirectResponse($this->card($sessionId), 303);
    }

    /**
     * What the card draws of the session walk-in: Walk-in, the walk-in's page, where the person may make a
     * code, and how many people are paying. The person may make a code as one of the session's instructors
     * who may take its attendance now, while it is not canceled and its attendance is not submitted, which is
     * who the server lets make one.
     *
     * @param  Session  $session  The class.
     * @return array{page: ?string, paying: int}
     */
    public function of(Session $session): array
    {
        return [
            'page' => $this->mayMake($session) ? $this->urls->route('portal.teaching.walkIn', ['sessionId' => $session->id]) : null,
            'paying' => self::payingAmong($this->codes($session->id) ?? []),
        ];
    }

    /**
     * What the walk-in's page draws (EVT-40, POR-12): the panel of the code kept, open, paying, used or ended,
     * the last two said once; where none is kept, a code made as the page opens, as Walk-in made one
     * (`createWalkInCode`, a key of its own), and drawn open; the refusal of that code, or of New code or Add
     * another walk-in that came back here, in the server's words; and the forms New code, Add another walk-in
     * and Close send. Nothing is made, and nothing is drawn but the refusal, where the person may not make a
     * code ({@see self::mayMake()}), which `offered` says.
     *
     * @param  Request  $request  The request, for the key New code carries.
     * @param  Session  $session  The class.
     * @param  ?ShownRefusal  $refused  The refusal the last press of New code or Add another walk-in left; null for none.
     * @return array{offered: bool, make: ?array{action: string, key: string}, close: string, panel: ?array{state: CodePanelState, names: list<string>, address: ?string}, refusal: ?ShownRefusal}
     */
    public function page(Request $request, Session $session, ?ShownRefusal $refused): array
    {
        $mayMake = $this->mayMake($session);
        $panel = $mayMake ? $this->panel($session->id, $this->codes($session->id)) : null;
        $refusal = $refused;
        if ($mayMake && $panel === null && $refusal === null) {
            $code = $this->api->createWalkInCode($session->id, $this->keys->fresh());
            if ($code instanceof Refusal) {
                $refusal = ShownRefusal::of($code);
            } else {
                $this->keepMade($session->id, $code);
                $panel = $code->secret === null || $code->secret === '' ? null : $this->open($session->id, $code->id, $code->secret);
            }
        }

        return [
            'offered' => $mayMake,
            'make' => $mayMake ? [
                'action' => $this->urls->route('portal.teaching.walkInCodes', ['sessionId' => $session->id]),
                'key' => $this->keys->forForm($request, self::FORM),
            ] : null,
            'close' => $this->urls->route('portal.teaching.walkInCode.close', ['sessionId' => $session->id]),
            'panel' => $panel,
            'refusal' => $refusal,
        ];
    }

    /**
     * How many people are paying for a seat at the session with one of its codes; none where the codes
     * cannot be read. The admin's attendance page asks it for the box that confirms Submit attendance.
     *
     * @param  string  $sessionId  The session.
     */
    public function payingAt(string $sessionId): int
    {
        return self::payingAmong($this->codes($sessionId) ?? []);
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
     * Whether the signed-in person may make a code for the session: one of its instructors, who may take
     * its attendance now, while it is not canceled and its attendance is not submitted.
     *
     * @param  Session  $session  The class.
     */
    public function mayMake(Session $session): bool
    {
        $personId = $this->person->id();
        if ($personId === null || $session->yours?->mayTakeAttendance !== true || $session->attendanceSubmittedAt !== null || $session->cancellation !== null) {
            return false;
        }

        return array_any($session->instructors ?? [], static fn (SessionInstructor $instructor): bool => $instructor->id === $personId);
    }

    /**
     * How many of some codes a person is paying with.
     *
     * @param  list<WalkInCode>  $codes  The codes.
     */
    private static function payingAmong(array $codes): int
    {
        return count(array_filter($codes, static fn (WalkInCode $code): bool => $code->status === WalkInCodeStatus::Paying));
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
     * The session's codes, newest first; null where they cannot be read.
     *
     * @param  string  $sessionId  The class.
     * @return ?list<WalkInCode>
     */
    private function codes(string $sessionId): ?array
    {
        $list = $this->api->listWalkInCodes($sessionId);

        return $list instanceof Refusal ? null : $list->items;
    }

    /**
     * The panel of the code kept for the session, where it is the newest this person made: open with the
     * address to draw while its secret is kept, paying, used with the names of the people on the roster by
     * it, a person and the people they registered, or ended. The secret is forgotten once the code is not open, and the code once the panel has said
     * it was used or ran out, or once a newer code of the person's stands in its place. Nothing is
     * forgotten where the codes cannot be read.
     *
     * @param  string  $sessionId  The class.
     * @param  ?list<WalkInCode>  $codes  The session's codes, newest first; null where they cannot be read.
     * @return ?array{state: CodePanelState, names: list<string>, address: ?string} Null where no panel is drawn.
     */
    private function panel(string $sessionId, ?array $codes): ?array
    {
        $kept = $this->kept()[$sessionId] ?? null;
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
            $this->forget($sessionId);

            return null;
        }

        return match ($newest->status) {
            WalkInCodeStatus::Open => $this->open($sessionId, $newest->id, $kept['secret']),
            WalkInCodeStatus::Paying => $this->paying($sessionId, $newest->id),
            WalkInCodeStatus::Used => $this->done($sessionId, CodePanelState::Used, array_map(static fn (WalkInCodeRegistration $registration): string => $registration->person->name, $newest->registrations ?? [])),
            default => $this->done($sessionId, CodePanelState::Ended, []),
        };
    }

    /**
     * The open panel, with the address its QR code is drawn from; none where the secret is no longer kept.
     *
     * @param  string  $sessionId  The class.
     * @param  string  $codeId  The code.
     * @param  ?string  $secret  Its secret, where it is kept.
     * @return ?array{state: CodePanelState, names: list<string>, address: ?string}
     */
    private function open(string $sessionId, string $codeId, #[\SensitiveParameter] ?string $secret): ?array
    {
        if ($secret === null) {
            $this->forget($sessionId);

            return null;
        }

        return ['state' => CodePanelState::Open, 'names' => [], 'address' => $this->urls->route('walkIn.land', ['code' => $codeId, 'secret' => $secret])];
    }

    /**
     * The paying panel: the secret is forgotten, the code kept.
     *
     * @param  string  $sessionId  The class.
     * @param  string  $codeId  The code.
     * @return array{state: CodePanelState, names: list<string>, address: ?string}
     */
    private function paying(string $sessionId, string $codeId): array
    {
        $this->store($sessionId, ['id' => $codeId, 'secret' => null, 'expiresAt' => null]);

        return ['state' => CodePanelState::Paying, 'names' => [], 'address' => null];
    }

    /**
     * The panel of a code used or ended, said once: the code is forgotten.
     *
     * @param  string  $sessionId  The class.
     * @param  CodePanelState  $state  Used or ended.
     * @param  list<string>  $names  The names of the people on the roster by it, for a code used, in the order registered.
     * @return array{state: CodePanelState, names: list<string>, address: ?string}
     */
    private function done(string $sessionId, CodePanelState $state, array $names): array
    {
        $this->forget($sessionId);

        return ['state' => $state, 'names' => $names, 'address' => null];
    }

    /**
     * Keep a code just made for its session, where the server gave its secret.
     *
     * @param  string  $sessionId  The class.
     * @param  WalkInCode  $code  The code made.
     */
    private function keepMade(string $sessionId, WalkInCode $code): void
    {
        if ($code->secret !== null && $code->secret !== '') {
            $this->keep($sessionId, $code->id, $code->secret, $code->expiresAt);
        }
    }

    /**
     * Keep a code just made for its session, in place of one kept before for it.
     *
     * @param  string  $sessionId  The class.
     * @param  string  $codeId  The code.
     * @param  string  $secret  Its secret.
     * @param  \DateTimeImmutable  $expiresAt  When the code runs out.
     */
    private function keep(string $sessionId, string $codeId, #[\SensitiveParameter] string $secret, \DateTimeImmutable $expiresAt): void
    {
        $this->store($sessionId, ['id' => $codeId, 'secret' => $secret, 'expiresAt' => $expiresAt->getTimestamp()]);
    }

    /**
     * Put an entry for a session in place of the one before, last, keeping at most a few.
     *
     * @param  string  $sessionId  The class.
     * @param  array{id: string, secret: ?string, expiresAt: ?int}  $entry  The code, and its secret with when it runs out, where it is kept.
     */
    private function store(string $sessionId, #[\SensitiveParameter] array $entry): void
    {
        $kept = $this->kept();
        unset($kept[$sessionId]);
        $kept[$sessionId] = $entry;
        $this->sessionStore->put(self::SESSION, array_slice($kept, -self::MOST, null, true));
    }

    /**
     * Forget the code kept for a session.
     *
     * @param  string  $sessionId  The class.
     */
    private function forget(string $sessionId): void
    {
        $kept = $this->kept();
        if (! isset($kept[$sessionId])) {
            return;
        }
        unset($kept[$sessionId]);
        if ($kept === []) {
            $this->sessionStore->forget(self::SESSION);

            return;
        }
        $this->sessionStore->put(self::SESSION, $kept);
    }

    /**
     * Every code kept, by session; what is not of the form kept is left out. A secret kept past the moment its
     * code runs out, or kept with no such moment, is dropped from the session, and the code's id kept.
     *
     * @return array<string, array{id: string, secret: ?string, expiresAt: ?int}>
     */
    private function kept(): array
    {
        $stored = $this->sessionStore->get(self::SESSION);
        $now = $this->clock->now()->getTimestamp();
        $kept = [];
        $changed = false;
        foreach (is_array($stored) ? $stored : [] as $sessionId => $entry) {
            if (! is_string($sessionId) || ! is_array($entry) || ! is_string($entry['id'] ?? null)) {
                $changed = true;

                continue;
            }
            $secret = is_string($entry['secret'] ?? null) ? $entry['secret'] : null;
            $expiresAt = is_int($entry['expiresAt'] ?? null) ? $entry['expiresAt'] : null;
            if ($secret !== null && ($expiresAt === null || $expiresAt <= $now)) {
                $secret = null;
                $changed = true;
            }
            $kept[$sessionId] = ['id' => $entry['id'], 'secret' => $secret, 'expiresAt' => $secret === null ? null : $expiresAt];
        }
        if ($changed) {
            $this->sessionStore->put(self::SESSION, $kept);
        }

        return $kept;
    }

    /**
     * The card.
     *
     * @param  string  $sessionId  The class.
     */
    private function card(string $sessionId): string
    {
        return $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]);
    }
}
