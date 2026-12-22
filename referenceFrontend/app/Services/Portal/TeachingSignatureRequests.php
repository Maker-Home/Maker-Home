<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\CreateSignatureRequestRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\Session;
use App\ApiClient\SignatureRequest;
use App\ApiClient\SignatureRequestDelivery;
use App\ApiClient\SignatureRequestStatus;
use App\Enums\CodePanelState;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Sessions\RosterActions;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use App\Support\Sessions\RosterLine;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The signature requests of a roster (docs/design.md AGR-6, POR-12, EVT-9): Show code to sign on the row of
 * a person waiting to sign, which opens the page of their code to sign in the kit's modal ({@see self::page()}),
 * and Email the link on their sheet, which makes a signature request (`createSignatureRequest`) and comes back
 * to the roster; the page's code panel of the newest code this browser made for the class, read from the
 * class's requests (`listSessionSignatureRequests`), with its New code, which makes another and comes back to
 * the page; and, for each person waiting, the line that says where their newest link went. The teaching card
 * and the admin's attendance page both draw it, each with its own routes.
 *
 * The code's secret, which the server gives once, is kept in the session store on the frontend's own
 * server, encrypted, under {@see self::SESSION} by the session ({@see SigningCodeKeeper}), and nowhere else: never in an address of the
 * roster, a link, a field or the log. The page puts it into the page only inside the address the script
 * draws the QR code from. It is kept while that code is open, with the moment the code runs out beside it,
 * and any read of the keeper past that moment drops it ({@see self::dropRunOut()}). It is forgotten sooner
 * once the code is read as anything else, when another code is made, on Close, and with the rest of the
 * session on a sign-out. The request's id, its check-in and the name it is for, which are no credential,
 * are kept beside it until the panel has shown that the code was signed or ended, or is closed.
 *
 * The class's requests are read only where someone waits to sign or a code is kept, so a roster
 * with nobody waiting costs no call.
 */
final readonly class TeachingSignatureRequests
{
    /** The session key the codes are kept under, by their session's id. */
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
    public const string SENT = 'Link sent';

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
     * there, the document by its title, or "it" where none is given, when they are checked in, and whom
     * it is for with how long it lasts.
     *
     * @param  string  $name  The name it is for.
     * @param  int  $minutes  How long the code lasts.
     * @param  ?string  $title  The title of the document it asks; null where none is given.
     * @param  bool  $more  Whether more than this one is left to sign before they are checked in.
     * @return list<string>
     */
    public static function steps(string $name, int $minutes, ?string $title = null, bool $more = false): array
    {
        return [
            'They scan this code with their phone.',
            'They read '.($title ?? 'it').' and sign it there.',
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
     * form says: a code, the code page's New code, kept for its panel and back to that page, refused or not;
     * or an email, back to the roster with the sentence that it was sent. A refusal of the email goes back to
     * the sheet it was sent from, with what was typed, or to the roster.
     *
     * @param  Request  $request  The form, with its idempotency key, the document it asks and, for an email, the address typed.
     * @param  string  $sessionId  The class.
     * @param  string  $registrationId  The registration, which names the form.
     * @param  string  $checkInId  The check-in that waits to sign.
     * @param  string  $backTo  The roster's address.
     * @param  string  $sheetAt  The person's sheet, where a refusal of the email goes back to.
     * @param  \Closure(?string): string  $codeAt  The page of the person's code to sign, asking a document where one is named, where a code goes back to.
     */
    public function make(Request $request, string $sessionId, string $registrationId, string $checkInId, string $backTo, string $sheetAt, \Closure $codeAt): RedirectResponse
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
                : $this->outcome->refused($request, $made, 'createSignatureRequest', self::codeForm($registrationId, $documentId), $codeAt($documentId));
        }
        if ($email) {
            return $this->outcome->done($request, $backTo, self::SENT);
        }
        $this->keepMade($sessionId, $checkInId, $made);

        return new RedirectResponse($codeAt($documentId), 303);
    }

    /**
     * The page of one person's code to sign, which Show code on their row or their sheet opens in the kit's
     * modal (POR-12, AGR-6): the code kept for them, where this browser keeps one for them asking the document
     * named, in its state, open, signed or ended, said once as the panel says it; otherwise, for a person
     * waiting to sign, a code made now as the press made it (`createSignatureRequest`, delivery `code`, a key of
     * its own), asking the document named, or the server's own choice where none is, and kept for the panel.
     * A person with nothing left to sign and no code kept is said so. New code is offered while the person
     * waits and may be asked a code (`permitted`), asking the code's own document, or the first left where
     * the code was signed; a refusal of the code made now, or of New code (the roster's form of the person's
     * code, {@see self::codeForm()}), is given to be drawn in the page.
     *
     * @param  Request  $request  The request, for the key New code carries and a refusal of it.
     * @param  Session  $session  The class.
     * @param  list<RosterLine>  $lines  The roster.
     * @param  RosterLine  $line  The person, as the roster reads them now.
     * @param  ?string  $documentId  The document the code asks; null where the press names none.
     * @param  string  $requestAt  Where New code sends: the person's check-in's requests; an empty string where they have no check-in.
     * @param  string  $close  The address Close sends to.
     * @param  bool  $permitted  Whether the person may take the class's attendance.
     * @param  ?ShownRefusal  $refused  The refusal the last press of the person's code left; null for none.
     * @return array{panel: ?array{state: CodePanelState, name: string, address: ?string, minutes: int, documentId: ?string, title: ?string}, newCode: ?array{action: string, key: string, fields: array<string, string>}, close: string, words: ?array{steps?: list<string>, used?: string}, refusal: ?ShownRefusal, nothingLeft: bool, notPermitted: bool} With `nothingLeft` where the person has nothing left to sign and no code is kept for them, and `notPermitted` where they wait and the person may not ask them a code.
     */
    public function page(Request $request, Session $session, array $lines, RosterLine $line, ?string $documentId, string $requestAt, string $close, bool $permitted, ?ShownRefusal $refused): array
    {
        $waiting = $line->waiting() && $line->checkInId !== null && $requestAt !== '';
        $kept = $this->kept()[$session->id] ?? null;
        $panel = null;
        if ($kept !== null && $kept['checkInId'] === $line->checkInId) {
            $panel = $this->panel($session->id, $kept, $this->requests($session->id));
            if ($panel !== null && $documentId !== null && $panel['documentId'] !== null && $panel['documentId'] !== $documentId) {
                $panel = null;
            }
        }
        $refusal = $refused;
        if ($panel === null && $refusal === null && $waiting && $permitted) {
            $made = $this->api->createSignatureRequest((string) $line->checkInId, new CreateSignatureRequestRequest(delivery: SignatureRequestDelivery::Code, documentId: $documentId ?? Omitted::Field), $this->keys->fresh());
            if ($made instanceof Refusal) {
                $refusal = ShownRefusal::of($made);
            } else {
                $this->keepMade($session->id, (string) $line->checkInId, $made);
                $kept = $this->kept()[$session->id] ?? null;
                $panel = $kept === null ? null : $this->panel($session->id, $kept, [$made]);
            }
        }
        $asks = match (true) {
            $panel === null => $documentId,
            $panel['state'] === CodePanelState::Used => $line->signs()[0]['documentId'] ?? null,
            default => $panel['documentId'],
        };
        $newCode = $permitted && $waiting && $panel !== null ? [
            'action' => $requestAt,
            'key' => $this->keys->forForm($request, self::codeForm($line->registrationId, $asks)),
            'fields' => $asks === null ? [] : [self::DOCUMENT => $asks],
        ] : null;

        return [
            'panel' => $panel,
            'newCode' => $newCode,
            'close' => $close,
            'words' => $panel === null ? null : self::words($panel, self::lineOf($lines, (string) $line->checkInId)),
            'refusal' => $refusal,
            'nothingLeft' => $panel === null && $refusal === null && ! $waiting,
            'notPermitted' => $panel === null && $refusal === null && $waiting && ! $permitted,
        ];
    }

    /**
     * The refusal the last press of one person's code left, where it was theirs: a code made, or New code,
     * whichever document it asked ({@see self::codeForm()}); null for none.
     *
     * @param  FormFaults  $faults  What the last form left.
     * @param  string  $registrationId  The registration.
     */
    public static function refusalOf(FormFaults $faults, string $registrationId): ?ShownRefusal
    {
        $base = self::codeForm($registrationId);
        $form = $faults->form;

        return $form !== null && ($form === $base || str_starts_with($form, $base.' ')) ? $faults->refusal : null;
    }

    /**
     * Close the panel: forget the code kept for the session, and go back to the roster. It calls nothing:
     * the code runs out by itself.
     *
     * @param  string  $sessionId  The class.
     * @param  string  $backTo  The roster's address.
     */
    public function close(string $sessionId, string $backTo): RedirectResponse
    {
        $this->forget($sessionId);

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
     * What a roster draws of the signature requests: for each person waiting, Show code to sign, a link to the
     * page of their code ({@see self::page()}), and the line of their newest link, and where more than one
     * document is left to sign (their line's `toSign`), a link for each, each naming the document. Show code
     * to sign is pressed only where `permitted`. The page decides nothing of who is checked in: it offers what
     * the server names as left, and the check-in is the server's. The class's requests are read only where
     * someone waits, or taken from what the page read already.
     *
     * @param  Session  $session  The class.
     * @param  list<RosterLine>  $lines  The roster.
     * @param  \Closure(string, ?string): string  $codeAt  The page of a registration's code, asking a document where one is named.
     * @param  bool  $permitted  Whether the person may take the class's attendance.
     * @param  ?list<SignatureRequest>  $requests  The class's requests, newest first, as the page read them with the class; null to read them here.
     * @return array{rows: array<string, array{href: string, permitted: bool, sent: ?string, documents: list<array{documentId: string, title: string, href: string}>}>}
     */
    public function of(Session $session, array $lines, \Closure $codeAt, bool $permitted, ?array $requests = null): array
    {
        $waiting = array_values(array_filter($lines, static fn (RosterLine $line): bool => $line->waiting() && $line->checkInId !== null));
        $requests = $waiting === [] ? [] : $requests ?? $this->requests($session->id);
        $sent = self::sentLines($requests ?? [], $this->organization->zone());
        $rows = [];
        foreach ($waiting as $line) {
            $checkInId = (string) $line->checkInId;
            $signs = $line->signs();
            $rows[$checkInId] = [
                'href' => $codeAt($line->registrationId, $signs[0]['documentId'] ?? null),
                'permitted' => $permitted,
                'sent' => $sent[$checkInId] ?? null,
                'documents' => array_map(static fn (array $sign): array => [...$sign, 'href' => $codeAt($line->registrationId, $sign['documentId'])], $signs),
            ];
        }

        return ['rows' => $rows];
    }

    /**
     * The panel's words where they say more than the plain ones (`steps` and `used`, as the shared panel
     * takes them): an open code says the title of the document it asks, and where the person has more than
     * that one left to sign, that they are checked in once everything is; a code signed through, where the
     * roster still has the person waiting, says what they signed and what is left. Null where the plain
     * words stand.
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
            $title = $asked->title ?? $panel['title'];
            $more = count($line->toSign) > 1;

            return $title === null && ! $more ? null : ['steps' => self::steps($panel['name'], $panel['minutes'], $title, $more)];
        }
        if ($panel['state'] !== CodePanelState::Used || ! $line->waiting()) {
            return null;
        }

        return ['used' => self::usedWords($panel['name'], $panel['title'], array_column($line->signs(), 'title'))];
    }

    /**
     * The person on the roster a check-in is theirs.
     *
     * @param  list<RosterLine>  $lines  The roster.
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
     * @param  string  $sessionId  The class.
     * @return ?list<SignatureRequest>
     */
    private function requests(string $sessionId): ?array
    {
        $list = $this->api->listSessionSignatureRequests($sessionId, null, self::MOST);

        return $list instanceof Refusal ? null : $list->items;
    }

    /**
     * The panel of the code kept for the session: open with the address to draw while its secret is kept,
     * signed with the name it was for, or ended. The secret is forgotten once the code is not open, and
     * the code once the panel has said it was signed or ended, or once it is not among the class's
     * requests. Nothing is forgotten where the requests cannot be read.
     *
     * @param  string  $sessionId  The class.
     * @param  ?array{id: string, checkInId: string, name: string, secret: ?string, expiresAt: ?int}  $kept  The code kept; null for none.
     * @param  ?list<SignatureRequest>  $requests  The class's requests, newest first; null where they cannot be read.
     * @return ?array{state: CodePanelState, name: string, address: ?string, minutes: int, documentId: ?string, title: ?string} Null where no panel is drawn, with the document the code asks and its title where the request names it.
     */
    private function panel(string $sessionId, ?array $kept, ?array $requests): ?array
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
            $this->forget($sessionId);

            return null;
        }
        $name = $found->forName !== '' ? $found->forName : $kept['name'];

        $shown = match ($found->status) {
            SignatureRequestStatus::Open => $this->open($sessionId, $found, $kept['secret'], $name),
            SignatureRequestStatus::Signed => $this->done($sessionId, CodePanelState::Used, $name),
            default => $this->done($sessionId, CodePanelState::Ended, $name),
        };

        return $shown === null ? null : [...$shown, 'documentId' => $found->agreement?->documentId, 'title' => $found->agreement?->title];
    }

    /**
     * The open panel, with the address its QR code is drawn from and the minutes the code lasts; none
     * where the secret is no longer kept.
     *
     * @param  string  $sessionId  The class.
     * @param  SignatureRequest  $signatureRequest  The request.
     * @param  ?string  $secret  Its secret, where it is kept.
     * @param  string  $name  The name it is for.
     * @return ?array{state: CodePanelState, name: string, address: ?string, minutes: int}
     */
    private function open(string $sessionId, SignatureRequest $signatureRequest, #[\SensitiveParameter] ?string $secret, string $name): ?array
    {
        if ($secret === null) {
            $this->forget($sessionId);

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
     * @param  string  $sessionId  The class.
     * @param  CodePanelState  $state  Used or ended.
     * @param  string  $name  The name it was for.
     * @return array{state: CodePanelState, name: string, address: ?string, minutes: int}
     */
    private function done(string $sessionId, CodePanelState $state, string $name): array
    {
        $this->forget($sessionId);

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
            $checkInId = $signatureRequest->checkInId;
            if ($checkInId === null || isset($lines[$checkInId]) || $signatureRequest->delivery !== SignatureRequestDelivery::Email || $signatureRequest->createdAt === null) {
                continue;
            }
            $lines[$checkInId] = self::sentLine($signatureRequest->addressHint, $signatureRequest->addressTyped === true, $signatureRequest->createdAt->setTimezone($zone)->format('g:i'));
        }

        return $lines;
    }

    /**
     * Keep a code just made for a check-in, where the server gave its secret.
     *
     * @param  string  $sessionId  The class.
     * @param  string  $checkInId  The check-in it waits on.
     * @param  SignatureRequest  $made  The request made.
     */
    private function keepMade(string $sessionId, string $checkInId, SignatureRequest $made): void
    {
        if ($made->secret !== null && $made->secret !== '') {
            $this->keep($sessionId, ['id' => $made->id, 'checkInId' => $checkInId, 'name' => $made->forName, 'secret' => $made->secret, 'expiresAt' => $made->expiresAt->getTimestamp()]);
        }
    }

    /**
     * Keep a code just made for its session, in place of one kept before for it.
     *
     * @param  string  $sessionId  The class.
     * @param  array{id: string, checkInId: string, name: string, secret: string, expiresAt: int}  $entry  The request, its check-in, the name it is for, its secret and when it runs out.
     */
    private function keep(string $sessionId, #[\SensitiveParameter] array $entry): void
    {
        $this->codes->keep(self::SESSION, $sessionId, ['id' => $entry['id'], 'about' => $entry['checkInId'], 'name' => $entry['name'], 'secret' => $entry['secret'], 'expiresAt' => $entry['expiresAt']]);
    }

    /**
     * Forget the code kept for a session.
     *
     * @param  string  $sessionId  The class.
     */
    private function forget(string $sessionId): void
    {
        $this->codes->forget(self::SESSION, $sessionId);
    }

    /**
     * Every code kept, by session, each with the check-in it waits on ({@see SigningCodeKeeper::kept()}).
     *
     * @return array<string, array{id: string, checkInId: string, name: string, secret: ?string, expiresAt: ?int}>
     */
    private function kept(): array
    {
        return array_map(static fn (array $entry): array => ['id' => $entry['id'], 'checkInId' => $entry['about'], 'name' => $entry['name'], 'secret' => $entry['secret'], 'expiresAt' => $entry['expiresAt']],
            $this->codes->kept(self::SESSION));
    }
}
