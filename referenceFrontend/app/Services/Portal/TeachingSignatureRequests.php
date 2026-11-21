<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CreateSignatureRequestRequest;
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
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The signature requests of a roster (docs/design.md AGR-6, POR-12, EVT-9): Show code to sign on the row of
 * a person waiting on the waiver, and Email the link on their sheet, each making a signature request
 * (`createSignatureRequest`) and coming back to the roster; the kit's code panel of the newest code this
 * browser made for the class, read from the class's requests (`listEventSignatureRequests`); and, for each
 * person waiting, the line that says where their newest link went. The teaching card and the admin's
 * attendance page both draw it, each with its own routes.
 *
 * The code's secret, which the server gives once, is kept in the session store on the frontend's own
 * server, encrypted, under {@see self::SESSION} by the event ({@see SigningCodeKeeper}), and nowhere else: never in an address of the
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

    /** The form field of the document a request asks, one of the check-in's `toSign`. */
    public const string DOCUMENT = 'documentId';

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

    /** The minutes a code lasts where the request does not say when it was made. */
    private const int MINUTES = 10;

    /**
     * @param  ApiClient  $api  The API.
     * @param  SigningCodeKeeper  $codes  Where the code is kept.
     * @param  UrlGenerator  $urls  The address a code opens.
     * @param  FormOutcome  $outcome  Back to the roster or the sheet with a refusal, or with the sentence that a link was sent.
     * @param  IdempotencyKeys  $keys  The key each press carries.
     * @param  OrganizationTime  $organization  The time zone the time a link was sent is shown in.
     */
    public function __construct(
        private ApiClient $api,
        private SigningCodeKeeper $codes,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private IdempotencyKeys $keys,
        private OrganizationTime $organization,
    ) {}

    /**
     * The name the code's press of one person's row is refused under, and the key it carries is put back
     * for: one for each document the row offers a code for, by its id after a space, so each press keeps
     * a key of its own; the row's own name where the press names no document.
     *
     * @param  string  $registrationId  The registration.
     * @param  ?string  $documentId  The document the code asks; null where the press names none.
     */
    public static function codeForm(string $registrationId, ?string $documentId = null): string
    {
        return RosterActions::form('signingCode', $registrationId).($documentId === null ? '' : ' '.$documentId);
    }

    /**
     * The name Email the link on one person's sheet is refused under, and the key it carries is put back
     * for: one for each document the sheet offers a Send for, by its id after a space, so each Send keeps
     * a form and a key of its own; the sheet's own name where the form names no document.
     *
     * @param  string  $registrationId  The registration.
     * @param  ?string  $documentId  The document the link asks; null where the form names none.
     */
    public static function emailForm(string $registrationId, ?string $documentId = null): string
    {
        return RosterActions::form('signingEmail', $registrationId).($documentId === null ? '' : ' '.$documentId);
    }

    /**
     * The document an Email the link form of one person's sheet names, where the form refused is one of
     * theirs ({@see self::emailForm()}): the document's id, an empty string for the form that names none,
     * and null where the form refused is not one of this person's.
     *
     * @param  ?string  $form  The form refused; null for none.
     * @param  string  $registrationId  The registration.
     */
    public static function emailDocumentOf(?string $form, string $registrationId): ?string
    {
        $base = self::emailForm($registrationId);

        return match (true) {
            $form === null => null,
            $form === $base => '',
            str_starts_with($form, $base.' ') => substr($form, strlen($base) + 1),
            default => null,
        };
    }

    /**
     * The lines of the open code panel: what the person does with the code, what they read and sign
     * there, the waiver or the agreement by its title, when they are checked in, and whom it is for with
     * how long it lasts.
     *
     * @param  string  $name  The name it is for.
     * @param  int  $minutes  How long the code lasts.
     * @param  ?string  $title  The title of the agreement it asks; null for the waiver.
     * @param  bool  $more  Whether more than this one is left to sign before they are checked in.
     * @return list<string>
     */
    public static function steps(string $name, int $minutes, ?string $title = null, bool $more = false): array
    {
        return [
            'They scan this code with their phone.',
            'They read '.($title ?? 'the waiver').' and sign it there.',
            $more ? 'Once everything is signed, they\'re checked in.' : 'Once signed, they\'re checked in.',
            'For '.$name.' only. The code lasts '.$minutes.' minutes.',
        ];
    }

    /**
     * What the panel says of a code signed through: that the person is checked in, or, where the roster
     * still has them waiting on more, what they signed and what is left.
     *
     * @param  string  $name  The name it was for.
     * @param  ?string  $signed  The title of what they signed through it; null for none given.
     * @param  list<string>  $left  What is still left to sign, as the row reads each; empty for nothing.
     */
    public static function usedWords(string $name, ?string $signed = null, array $left = []): string
    {
        if ($left === []) {
            return $name.' signed and is checked in.';
        }

        return $name.' signed'.($signed === null || $signed === '' ? '' : ' '.$signed).'. Still to sign: '.RosterLine::joined($left).'.';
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
     * Make a signature request for a person waiting to sign, asking the document the form names (its
     * `documentId`, one of the check-in's `toSign`; none named, the server's own choice), by the way the
     * form says: a code, kept
     * for the panel, back to the roster; or an email, back to the roster with the sentence that it was
     * sent. A refusal of the code goes back to the roster; a refusal of the email goes back to the sheet it
     * was sent from, with what was typed.
     *
     * @param  Request  $request  The form, with its idempotency key, the document it asks and, for an email, the address typed.
     * @param  string  $eventId  The class.
     * @param  string  $registrationId  The registration, which names the form.
     * @param  string  $checkInId  The check-in that waits on the waiver.
     * @param  string  $backTo  The roster's address.
     * @param  string  $sheetAt  The person's sheet, where a refusal of the email goes back to.
     */
    public function make(Request $request, string $eventId, string $registrationId, string $checkInId, string $backTo, string $sheetAt): RedirectResponse
    {
        $email = FormInput::sent($request, self::DELIVERY) === SignatureRequestDelivery::Email->value;
        $documentId = FormInput::filled($request, self::DOCUMENT);
        $body = $email
            ? new CreateSignatureRequestRequest(delivery: SignatureRequestDelivery::Email, documentId: $documentId ?? Omitted::Field, email: FormInput::filled($request, self::EMAIL) ?? Omitted::Field)
            : new CreateSignatureRequestRequest(delivery: SignatureRequestDelivery::Code, documentId: $documentId ?? Omitted::Field);
        $made = $this->api->createSignatureRequest($checkInId, $body, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            $fromSheet = FormInput::sent($request, RosterActions::FROM_SHEET) === '1';

            return $email
                ? $this->outcome->refused($request, $made, 'createSignatureRequest', self::emailForm($registrationId, $documentId), $fromSheet ? $sheetAt : $backTo)
                : $this->outcome->refused($request, $made, 'createSignatureRequest', self::codeForm($registrationId, $documentId), $backTo);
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
     * sends, which asks the code's own document again, and the panel's words where they are not the
     * waiver's ({@see self::words()}); for each person waiting, the form of Show code to sign and the line
     * of their newest link, and where more than one document is left to sign (their line's `toSign`), a
     * form for each, each with the document's id and a key of its own; and whether the page reads itself
     * again, while the code is open or a link to a person still waiting is open. Show code to sign, New
     * code and Send are pressed only where `permitted`. The page decides nothing of who is checked in: it
     * offers what the server names as left, and the check-in is the server's.
     *
     * @param  Request  $request  The request, for the key each press carries.
     * @param  CalendarEvent  $event  The class.
     * @param  list<RosterLine>  $lines  The roster at the meeting.
     * @param  \Closure(string, string): string  $requestAt  The address a request for a registration and its check-in is made at.
     * @param  string  $close  The address Close sends to.
     * @param  bool  $permitted  Whether the person may take the class's attendance.
     * @return array{panel: ?array{state: CodePanelState, name: string, address: ?string, minutes: int, documentId: ?string, title: ?string}, newCode: ?array{action: string, key: string, fields: array<string, string>}, close: string, rows: array<string, array{action: string, key: string, permitted: bool, sent: ?string, documents: list<array{documentId: string, title: string, key: string}>}>, live: bool, words: ?array{steps?: list<string>, used?: string}}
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
            $signs = $line->signs();
            $first = $signs[0]['documentId'] ?? null;
            $rows[$checkInId] = [
                'action' => $requestAt($line->registrationId, $checkInId),
                'key' => $this->keys->forForm($request, self::codeForm($line->registrationId, $first)),
                'permitted' => $permitted,
                'sent' => $sent[$checkInId] ?? null,
                'documents' => array_map(fn (array $sign): array => [...$sign, 'key' => $this->keys->forForm($request, self::codeForm($line->registrationId, $sign['documentId']))], $signs),
            ];
            $live = $live || in_array($checkInId, $openLinks, true);
            if ($permitted && ($panel['state'] ?? null) === CodePanelState::Open && $kept !== null && $kept['checkInId'] === $checkInId) {
                $asks = $panel['documentId'] ?? null;
                $newCode = ['action' => $rows[$checkInId]['action'], 'key' => $this->keys->forForm($request, self::codeForm($line->registrationId, $asks)), 'fields' => $asks === null ? [] : [self::DOCUMENT => $asks]];
            }
        }
        $words = $panel === null || $kept === null ? null : self::words($panel, self::lineOf($lines, $kept['checkInId']));

        return ['panel' => $panel, 'newCode' => $newCode, 'close' => $close, 'rows' => $rows, 'live' => $live, 'words' => $words];
    }

    /**
     * The panel's words where they are not the waiver's (`steps` and `used`, as the shared panel takes
     * them): an open code that asks an agreement says its title, and where the person has more than that
     * one left to sign, that they are checked in once everything is; a code signed through, where the
     * roster still has the person waiting, says what they signed and what is left. Null where the waiver's
     * own words stand.
     *
     * @param  array{state: CodePanelState, name: string, address: ?string, minutes: int, documentId: ?string, title: ?string}  $panel  The panel of the code kept.
     * @param  ?RosterLine  $line  The person the code is for, as the roster reads them now; null where they are not on it.
     * @return ?array{steps?: list<string>, used?: string}
     */
    private static function words(array $panel, ?RosterLine $line): ?array
    {
        if ($line === null) {
            return null;
        }
        if ($panel['state'] === CodePanelState::Open) {
            $asked = null;
            foreach ($line->toSign as $sign) {
                if ($sign->documentId === $panel['documentId']) {
                    $asked = $sign;
                }
            }
            $title = $asked === null || $line->isWaiver($asked) ? null : $asked->title;
            $more = count($line->toSign) > 1;

            return $title === null && ! $more ? null : ['steps' => self::steps($panel['name'], $panel['minutes'], $title, $more)];
        }
        $waiting = $line->checkedInAt === null && $line->arrived && $line->toSign !== [];
        if ($panel['state'] !== CodePanelState::Used || ! $waiting) {
            return null;
        }

        return ['used' => self::usedWords($panel['name'], $panel['title'], array_column($line->signs(), 'title'))];
    }

    /**
     * The person on the roster a check-in is theirs.
     *
     * @param  list<RosterLine>  $lines  The roster at the meeting.
     * @param  string  $checkInId  The check-in.
     */
    private static function lineOf(array $lines, string $checkInId): ?RosterLine
    {
        foreach ($lines as $line) {
            if ($line->checkInId === $checkInId) {
                return $line;
            }
        }

        return null;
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
     * @return ?array{state: CodePanelState, name: string, address: ?string, minutes: int, documentId: ?string, title: ?string} Null where no panel is drawn, with the document the code asks and its title where the request names it.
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

        $shown = match ($found->status) {
            SignatureRequestStatus::Open => $this->open($eventId, $found, $kept['secret'], $name),
            SignatureRequestStatus::Signed => $this->done($eventId, CodePanelState::Used, $name),
            default => $this->done($eventId, CodePanelState::Ended, $name),
        };

        return $shown === null ? null : [...$shown, 'documentId' => $found->agreement?->documentId, 'title' => $found->agreement?->title];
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
     * Keep a code just made for its event, in place of one kept before for it.
     *
     * @param  string  $eventId  The class.
     * @param  array{id: string, checkInId: string, name: string, secret: string, expiresAt: int}  $entry  The request, its check-in, the name it is for, its secret and when it runs out.
     */
    private function keep(string $eventId, #[\SensitiveParameter] array $entry): void
    {
        $this->codes->keep(self::SESSION, $eventId, ['id' => $entry['id'], 'about' => $entry['checkInId'], 'name' => $entry['name'], 'secret' => $entry['secret'], 'expiresAt' => $entry['expiresAt']]);
    }

    /**
     * Forget the code kept for an event.
     *
     * @param  string  $eventId  The class.
     */
    private function forget(string $eventId): void
    {
        $this->codes->forget(self::SESSION, $eventId);
    }

    /**
     * Every code kept, by event, each with the check-in it waits on ({@see SigningCodeKeeper::kept()}).
     *
     * @return array<string, array{id: string, checkInId: string, name: string, secret: ?string, expiresAt: ?int}>
     */
    private function kept(): array
    {
        return array_map(static fn (array $entry): array => ['id' => $entry['id'], 'checkInId' => $entry['about'], 'name' => $entry['name'], 'secret' => $entry['secret'], 'expiresAt' => $entry['expiresAt']],
            $this->codes->kept(self::SESSION));
    }
}
