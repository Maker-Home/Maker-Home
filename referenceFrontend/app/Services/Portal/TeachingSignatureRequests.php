<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CreateSignatureRequestRequest;
use App\ApiClient\CreateSignatureRequestRequestDelivery;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\SignatureRequest;
use App\ApiClient\SignatureRequestDelivery;
use App\ApiClient\SignatureRequestStatus;
use App\Enums\CodePanelState;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Events\RosterActions;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Events\RosterLine;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * The signature requests of a roster (docs/design.md AGR-6, POR-12, EVT-9): Show code to sign on the row of
 * a person waiting on the waiver, and Email the link on their sheet, each making a signature request
 * (`createSignatureRequest`) and coming back to the roster; the kit's code panel of the newest code this
 * browser made for the class, read from the class's requests (`listEventSignatureRequests`); and, for each
 * person waiting, the line that says where their newest link went. The teaching card and the admin's
 * attendance page both draw it, each with its own routes.
 *
 * The code's secret, which the server gives once, is kept in the session store on the frontend's own
 * server, encrypted, under {@see self::SESSION} by the event, and nowhere else: never in an address of the
 * roster, a link, a field or the log. The page puts it into the page only inside the address the script
 * draws the QR code from. It is kept while that code is open, with the moment the code runs out beside it,
 * and any read of the keeper past that moment drops it ({@see self::dropRunOut()}). It is forgotten sooner
 * once the code is read as anything else, when another code is made, on Close, and with the rest of the
 * session on a sign-out. The request's id, its check-in and the name it is for, which are no credential,
 * are kept beside it until the panel has shown that the code was signed or ended, or is closed.
 *
 * The class's requests are read only where someone waits on the waiver or a code is kept, so a roster
 * with nobody waiting costs no call.
 */
final readonly class TeachingSignatureRequests
{
    /** The session key the codes are kept under, by their event's id. */
    public const string SESSION = 'teaching.signingCodes';

    /** The form field that says how the request reaches the person: `code` or `email`. */
    public const string DELIVERY = 'delivery';

    /** The form field of the address typed in place of the one on record. */
    public const string EMAIL = 'email';

    /** The id of the hidden form New code sends. */
    public const string NEW_CODE_FORM = 'signingNewCode';

    /** The id of the hidden form Close sends. */
    public const string CLOSE_FORM = 'signingClose';

    /** The sentence the roster says once a link is sent. */
    public const string SENT = 'Link sent.';

    /** What the waiting row says until a link is sent. */
    public const string ASK = 'Ask them to sign it on their phone.';

    /** How many of the class's requests are read: one page, as large as a list gives. */
    private const int MOST = 200;

    /** The most codes one session keeps at once; the oldest goes first. */
    private const int MOST_KEPT = 3;

    /** The minutes a code lasts where the request does not say when it was made. */
    private const int MINUTES = 10;

    /**
     * @param  ApiClient  $api  The API.
     * @param  Session  $session  Where the code is kept.
     * @param  UrlGenerator  $urls  The address a code opens.
     * @param  FormOutcome  $outcome  Back to the roster or the sheet with a refusal, or with the sentence that a link was sent.
     * @param  IdempotencyKeys  $keys  The key each press carries.
     * @param  ClockInterface  $clock  Now, against when each code runs out.
     * @param  OrganizationTime  $organization  The time zone the time a link was sent is shown in.
     */
    public function __construct(
        private ApiClient $api,
        private Session $session,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private IdempotencyKeys $keys,
        private ClockInterface $clock,
        private OrganizationTime $organization,
    ) {}

    /**
     * The name the code's press of one person's row is refused under, and the key it carries is put back for.
     *
     * @param  string  $registrationId  The registration.
     */
    public static function codeForm(string $registrationId): string
    {
        return RosterActions::form('signingCode', $registrationId);
    }

    /**
     * The name Email the link on one person's sheet is refused under.
     *
     * @param  string  $registrationId  The registration.
     */
    public static function emailForm(string $registrationId): string
    {
        return RosterActions::form('signingEmail', $registrationId);
    }

    /**
     * The lines of the open code panel: what the person does with the code, and whom it is for with how
     * long it lasts.
     *
     * @param  string  $name  The name it is for.
     * @param  int  $minutes  How long the code lasts.
     * @return list<string>
     */
    public static function steps(string $name, int $minutes): array
    {
        return [
            'They scan this code with their phone.',
            'They read the waiver and sign it there.',
            'Once signed, they\'re checked in.',
            'For '.$name.' only. The code lasts '.$minutes.' minutes.',
        ];
    }

    /**
     * What the panel says of a code signed through.
     *
     * @param  string  $name  The name it was for.
     */
    public static function usedWords(string $name): string
    {
        return $name.' signed and is checked in.';
    }

    /**
     * What the panel says of a code that ended unsigned.
     *
     * @param  string  $name  The name it was for.
     */
    public static function endedWords(string $name): string
    {
        return 'The code ran out. '.$name.' hasn\'t signed.';
    }

    /**
     * The line of a waiting row once a link was sent: where it went, in part, or that the sender typed
     * the address, and the time.
     *
     * @param  ?string  $hint  The address, in part; null where none is given.
     * @param  bool  $typed  Whether the sender typed the address.
     * @param  string  $time  The time it was sent.
     */
    public static function sentLine(?string $hint, bool $typed, string $time): string
    {
        return match (true) {
            $typed => 'Link sent to the address you typed at '.$time,
            $hint !== null && $hint !== '' => 'Link sent to '.$hint.' at '.$time,
            default => 'Link sent at '.$time,
        };
    }

    /**
     * Make a signature request for a person waiting on the waiver, by the way the form says: a code, kept
     * for the panel, back to the roster; or an email, back to the roster with the sentence that it was
     * sent. A refusal of the code goes back to the roster; a refusal of the email goes back to the sheet it
     * was sent from, with what was typed.
     *
     * @param  Request  $request  The form, with its idempotency key and, for an email, the address typed.
     * @param  string  $eventId  The class.
     * @param  string  $registrationId  The registration, which names the form.
     * @param  string  $checkInId  The check-in that waits on the waiver.
     * @param  string  $backTo  The roster's address.
     * @param  string  $sheetAt  The person's sheet, where a refusal of the email goes back to.
     */
    public function make(Request $request, string $eventId, string $registrationId, string $checkInId, string $backTo, string $sheetAt): RedirectResponse
    {
        $email = FormInput::sent($request, self::DELIVERY) === CreateSignatureRequestRequestDelivery::Email->value;
        $body = $email
            ? new CreateSignatureRequestRequest(CreateSignatureRequestRequestDelivery::Email, FormInput::filled($request, self::EMAIL) ?? Omitted::Field)
            : new CreateSignatureRequestRequest(CreateSignatureRequestRequestDelivery::Code);
        $made = $this->api->createSignatureRequest($checkInId, $body, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            $fromSheet = FormInput::sent($request, RosterActions::FROM_SHEET) === '1';

            return $email
                ? $this->outcome->refused($request, $made, 'createSignatureRequest', self::emailForm($registrationId), $fromSheet ? $sheetAt : $backTo)
                : $this->outcome->refused($request, $made, 'createSignatureRequest', self::codeForm($registrationId), $backTo);
        }
        if ($email) {
            return $this->outcome->done($request, $backTo, self::SENT);
        }
        if ($made->secret !== null && $made->secret !== '') {
            $this->keep($eventId, ['id' => $made->id, 'checkInId' => $checkInId, 'name' => $made->forName, 'secret' => $made->secret, 'expiresAt' => $made->expiresAt->getTimestamp()]);
        }

        return new RedirectResponse($backTo, 303);
    }

    /**
     * Close the panel: forget the code kept for the event, and go back to the roster. It calls nothing:
     * the code runs out by itself.
     *
     * @param  string  $eventId  The class.
     * @param  string  $backTo  The roster's address.
     */
    public function close(string $eventId, string $backTo): RedirectResponse
    {
        $this->forget($eventId);

        return new RedirectResponse($backTo, 303);
    }

    /**
     * Drop the secret of every code kept past the moment it runs out, whichever page reads the keeper.
     */
    public function dropRunOut(): void
    {
        $this->kept();
    }

    /**
     * What a roster draws of the signature requests: the panel of the code kept, with the form New code
     * sends; for each person waiting, the form of Show code to sign and the line of their newest link;
     * and whether the page reads itself again, while the code is open or a link to a person still waiting
     * is open. Show code to sign, New code and Send are pressed only where `permitted`.
     *
     * @param  Request  $request  The request, for the key each press carries.
     * @param  CalendarEvent  $event  The class.
     * @param  list<RosterLine>  $lines  The roster at the meeting.
     * @param  \Closure(string, string): string  $requestAt  The address a request for a registration and its check-in is made at.
     * @param  string  $close  The address Close sends to.
     * @param  bool  $permitted  Whether the person may take the class's attendance.
     * @return array{panel: ?array{state: CodePanelState, name: string, address: ?string, minutes: int}, newCode: ?array{action: string, key: string}, close: string, rows: array<string, array{action: string, key: string, permitted: bool, sent: ?string}>, live: bool}
     */
    public function of(Request $request, CalendarEvent $event, array $lines, \Closure $requestAt, string $close, bool $permitted): array
    {
        $waiting = array_values(array_filter($lines, static fn (RosterLine $line): bool => $line->checkedInAt === null && $line->arrived && $line->checkInId !== null));
        $kept = $this->kept()[$event->id] ?? null;
        $requests = $waiting === [] && $kept === null ? [] : $this->requests($event->id);
        $panel = $this->panel($event->id, $kept, $requests);
        $sent = self::sentLines($requests ?? [], $this->organization->zone());
        $openLinks = self::openLinks($requests ?? []);
        $rows = [];
        $newCode = null;
        $live = ($panel['state'] ?? null) === CodePanelState::Open;
        foreach ($waiting as $line) {
            $checkInId = (string) $line->checkInId;
            $rows[$checkInId] = [
                'action' => $requestAt($line->registrationId, $checkInId),
                'key' => $this->keys->forForm($request, self::codeForm($line->registrationId)),
                'permitted' => $permitted,
                'sent' => $sent[$checkInId] ?? null,
            ];
            $live = $live || in_array($checkInId, $openLinks, true);
            if ($permitted && ($panel['state'] ?? null) === CodePanelState::Open && $kept !== null && $kept['checkInId'] === $checkInId) {
                $newCode = ['action' => $rows[$checkInId]['action'], 'key' => $this->keys->forForm($request, self::codeForm($line->registrationId))];
            }
        }

        return ['panel' => $panel, 'newCode' => $newCode, 'close' => $close, 'rows' => $rows, 'live' => $live];
    }

    /**
     * The class's requests, newest first; null where they cannot be read.
     *
     * @param  string  $eventId  The class.
     * @return ?list<SignatureRequest>
     */
    private function requests(string $eventId): ?array
    {
        $list = $this->api->listEventSignatureRequests($eventId, null, self::MOST);

        return $list instanceof Refusal ? null : $list->items;
    }

    /**
     * The panel of the code kept for the event: open with the address to draw while its secret is kept,
     * signed with the name it was for, or ended. The secret is forgotten once the code is not open, and
     * the code once the panel has said it was signed or ended, or once it is not among the class's
     * requests. Nothing is forgotten where the requests cannot be read.
     *
     * @param  string  $eventId  The class.
     * @param  ?array{id: string, checkInId: string, name: string, secret: ?string, expiresAt: ?int}  $kept  The code kept; null for none.
     * @param  ?list<SignatureRequest>  $requests  The class's requests, newest first; null where they cannot be read.
     * @return ?array{state: CodePanelState, name: string, address: ?string, minutes: int} Null where no panel is drawn.
     */
    private function panel(string $eventId, ?array $kept, ?array $requests): ?array
    {
        if ($kept === null || $requests === null) {
            return null;
        }
        $found = null;
        foreach ($requests as $signatureRequest) {
            if ($signatureRequest->id === $kept['id']) {
                $found = $signatureRequest;
                break;
            }
        }
        if ($found === null) {
            $this->forget($eventId);

            return null;
        }
        $name = $found->forName !== '' ? $found->forName : $kept['name'];

        return match ($found->status) {
            SignatureRequestStatus::Open => $this->open($eventId, $found, $kept['secret'], $name),
            SignatureRequestStatus::Signed => $this->done($eventId, CodePanelState::Used, $name),
            default => $this->done($eventId, CodePanelState::Ended, $name),
        };
    }

    /**
     * The open panel, with the address its QR code is drawn from and the minutes the code lasts; none
     * where the secret is no longer kept.
     *
     * @param  string  $eventId  The class.
     * @param  SignatureRequest  $signatureRequest  The request.
     * @param  ?string  $secret  Its secret, where it is kept.
     * @param  string  $name  The name it is for.
     * @return ?array{state: CodePanelState, name: string, address: ?string, minutes: int}
     */
    private function open(string $eventId, SignatureRequest $signatureRequest, #[\SensitiveParameter] ?string $secret, string $name): ?array
    {
        if ($secret === null) {
            $this->forget($eventId);

            return null;
        }
        $minutes = $signatureRequest->createdAt === null
            ? self::MINUTES
            : max(1, (int) ceil(($signatureRequest->expiresAt->getTimestamp() - $signatureRequest->createdAt->getTimestamp()) / 60));

        return [
            'state' => CodePanelState::Open, 'name' => $name, 'minutes' => $minutes,
            'address' => $this->urls->route('signing.land', ['request' => $signatureRequest->id, 'secret' => $secret]),
        ];
    }

    /**
     * The panel of a code signed or ended, said once: the code is forgotten.
     *
     * @param  string  $eventId  The class.
     * @param  CodePanelState  $state  Used or ended.
     * @param  string  $name  The name it was for.
     * @return array{state: CodePanelState, name: string, address: ?string, minutes: int}
     */
    private function done(string $eventId, CodePanelState $state, string $name): array
    {
        $this->forget($eventId);

        return ['state' => $state, 'name' => $name, 'address' => null, 'minutes' => self::MINUTES];
    }

    /**
     * For each check-in, the line of its newest emailed link.
     *
     * @param  list<SignatureRequest>  $requests  The class's requests, newest first.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return array<string, string>
     */
    private static function sentLines(array $requests, \DateTimeZone $zone): array
    {
        $lines = [];
        foreach ($requests as $signatureRequest) {
            $checkInId = $signatureRequest->eventCheckInId;
            if ($checkInId === null || isset($lines[$checkInId]) || $signatureRequest->delivery !== SignatureRequestDelivery::Email || $signatureRequest->createdAt === null) {
                continue;
            }
            $lines[$checkInId] = self::sentLine($signatureRequest->addressHint, $signatureRequest->addressTyped === true, $signatureRequest->createdAt->setTimezone($zone)->format('g:i'));
        }

        return $lines;
    }

    /**
     * The check-ins with an emailed link still open.
     *
     * @param  list<SignatureRequest>  $requests  The class's requests.
     * @return list<string>
     */
    private static function openLinks(array $requests): array
    {
        $open = [];
        foreach ($requests as $signatureRequest) {
            if ($signatureRequest->eventCheckInId !== null && $signatureRequest->delivery === SignatureRequestDelivery::Email && $signatureRequest->status === SignatureRequestStatus::Open) {
                $open[] = $signatureRequest->eventCheckInId;
            }
        }

        return $open;
    }

    /**
     * Keep a code just made for its event, in place of one kept before for it, last, keeping at most a few.
     *
     * @param  string  $eventId  The class.
     * @param  array{id: string, checkInId: string, name: string, secret: string, expiresAt: int}  $entry  The request, its check-in, the name it is for, its secret and when it runs out.
     */
    private function keep(string $eventId, #[\SensitiveParameter] array $entry): void
    {
        $kept = $this->kept();
        unset($kept[$eventId]);
        $kept[$eventId] = $entry;
        $this->session->put(self::SESSION, array_slice($kept, -self::MOST_KEPT, null, true));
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
     * code runs out, or kept with no such moment, is dropped from the session, and the rest kept.
     *
     * @return array<string, array{id: string, checkInId: string, name: string, secret: ?string, expiresAt: ?int}>
     */
    private function kept(): array
    {
        $stored = $this->session->get(self::SESSION);
        $now = $this->clock->now()->getTimestamp();
        $kept = [];
        $changed = false;
        foreach (is_array($stored) ? $stored : [] as $eventId => $entry) {
            if (! is_string($eventId) || ! is_array($entry) || ! is_string($entry['id'] ?? null) || ! is_string($entry['checkInId'] ?? null)) {
                $changed = true;

                continue;
            }
            $secret = is_string($entry['secret'] ?? null) ? $entry['secret'] : null;
            $expiresAt = is_int($entry['expiresAt'] ?? null) ? $entry['expiresAt'] : null;
            if ($secret !== null && ($expiresAt === null || $expiresAt <= $now)) {
                $secret = null;
                $changed = true;
            }
            $kept[$eventId] = [
                'id' => $entry['id'], 'checkInId' => $entry['checkInId'], 'name' => is_string($entry['name'] ?? null) ? $entry['name'] : '',
                'secret' => $secret, 'expiresAt' => $secret === null ? null : $expiresAt,
            ];
        }
        if ($changed) {
            $this->session->put(self::SESSION, $kept);
        }

        return $kept;
    }
}
