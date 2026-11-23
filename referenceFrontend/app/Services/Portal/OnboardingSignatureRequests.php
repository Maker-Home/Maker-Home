<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\CreatePersonSignatureRequestRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\SignatureRequest;
use App\ApiClient\SignatureRequestDelivery;
use App\ApiClient\SignatureRequestStatus;
use App\Enums\CodePanelState;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\OnboardingFrom;
use App\Support\Portal\OnboardingWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The signature requests of onboarding's steps of agreements (docs/design.md MEM-22, AGR-5, AGR-6): Show code to sign
 * and New code, each making a code for the person to scan with their own phone
 * (`createPersonSignatureRequest`, delivery `code`) and coming back to the person's page; Email the link,
 * a link sent to the address on record or to one typed (delivery `email`); Close, which forgets the code
 * and calls nothing; and what the page draws of them: the kit's code panel of the code this browser made
 * for the person, read from the person's requests (the include `signatureRequests` of `readPerson`), the
 * line that says where the newest open link went, and whether the page reads itself again: only while a
 * code is shown on it.
 *
 * The code's secret, which the server gives once, is kept by the keeper the rosters use
 * ({@see SigningCodeKeeper}), under {@see self::SESSION} by the person, beside the agreement it asks, and
 * nowhere else: the page puts it only inside the address the script draws the QR code from. It is forgotten
 * once the code is read as anything else, when another code is made for the person, on Close, and with the
 * rest of the session on a sign-out.
 */
final readonly class OnboardingSignatureRequests
{
    /** The session key the codes are kept under, by the person's id. */
    public const string SESSION = 'onboarding.signingCodes';

    /** The name a refusal of Show code to sign or New code is kept under, drawn in its agreement's row. */
    public const string CODE_FORM = 'onboardingSigningCode';

    /** The name a refusal of Email the link is kept under, drawn in its modal. */
    public const string EMAIL_FORM = 'onboardingSigningEmail';

    /** The form field of the agreement asked. */
    public const string AGREEMENT = 'documentId';

    /** The sentence once a link is sent. */
    public const string SENT = 'Link sent.';

    /** The minutes a code lasts where the request does not say when it was made. */
    private const int MINUTES = 10;

    /**
     * @param  ApiClient  $api  The API.
     * @param  SigningCodeKeeper  $codes  Where the code is kept.
     * @param  UrlGenerator  $urls  The person's page, the modal's, and the address a code opens.
     * @param  FormOutcome  $outcome  Back to the page or the modal with a refusal, or with the sentence that a link was sent.
     * @param  IdempotencyKeys  $keys  The key each press carries.
     */
    public function __construct(
        private ApiClient $api,
        private SigningCodeKeeper $codes,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The lines of the open code panel.
     *
     * @param  string  $name  The name it is for.
     * @param  int  $minutes  How long the code lasts.
     * @return list<string>
     */
    public static function steps(string $name, int $minutes): array
    {
        return [
            'They scan this code with their phone.',
            'They read it and sign it there.',
            'For '.$name.' only. The code lasts '.$minutes.' minutes.',
        ];
    }

    /**
     * What the panel says of a code signed through.
     *
     * @param  string  $name  The name it was for.
     * @param  ?string  $agreement  The agreement's title; null where the request names none.
     */
    public static function usedWords(string $name, ?string $agreement): string
    {
        return $agreement === null || $agreement === '' ? $name.' signed.' : $name.' signed the '.$agreement.'.';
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
     * Make a signature request for the person, by the way the form says: a code, kept for the panel, back
     * to the person's page; or an email, back to the page with the sentence that it was sent. A refusal of
     * the code goes back to the page, drawn in its agreement's row; a refusal of the email goes back to its modal,
     * with what was typed.
     *
     * @param  Request  $request  The form, with the agreement, its idempotency key and, for an email, the address typed.
     * @param  string  $personId  The person.
     */
    public function make(Request $request, string $personId): RedirectResponse
    {
        $page = $this->urls->route('portal.onboarding.person', ['personId' => $personId, ...OnboardingFrom::query($request)]);
        $documentId = FormInput::text($request, self::AGREEMENT);
        $email = FormInput::sent($request, TeachingSignatureRequests::DELIVERY) === SignatureRequestDelivery::Email->value;
        $body = $email
            ? new CreatePersonSignatureRequestRequest($documentId, SignatureRequestDelivery::Email, FormInput::filled($request, TeachingSignatureRequests::EMAIL) ?? Omitted::Field)
            : new CreatePersonSignatureRequestRequest($documentId, SignatureRequestDelivery::Code);
        $made = $this->api->createPersonSignatureRequest($personId, $body, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $email
                ? $this->outcome->refused($request, $made, 'createPersonSignatureRequest', self::EMAIL_FORM, $this->urls->route('portal.onboarding.signatureRequests.email', ['personId' => $personId, ...OnboardingFrom::query($request)]))
                : $this->outcome->refused($request, $made, 'createPersonSignatureRequest', self::CODE_FORM, $page);
        }
        if ($email) {
            return $this->outcome->done($request, $page, self::SENT);
        }
        if ($made->secret !== null && $made->secret !== '') {
            $this->codes->keep(self::SESSION, $personId, ['id' => $made->id, 'about' => $made->agreement !== null ? $made->agreement->documentId : $documentId, 'name' => $made->forName, 'secret' => $made->secret, 'expiresAt' => $made->expiresAt->getTimestamp()]);
        }

        return new RedirectResponse($page, 303);
    }

    /**
     * Close the panel: forget the code kept for the person, and go back to their page. It calls nothing:
     * the code runs out by itself.
     *
     * @param  Request  $request  The press, whose address says where the person's page was opened from.
     * @param  string  $personId  The person.
     */
    public function close(Request $request, string $personId): RedirectResponse
    {
        $this->codes->forget(self::SESSION, $personId);

        return new RedirectResponse($this->urls->route('portal.onboarding.person', ['personId' => $personId, ...OnboardingFrom::query($request)]), 303);
    }

    /**
     * What the person's page draws of the signature requests: the panel of the code kept, with its lines
     * and the form New code sends; the line of the newest emailed link still open; and whether the page
     * reads itself again, only while the code is shown open: an emailed link, which may stay open for a
     * day, reads nothing, since the row already says where it went; `sentAbout` names that link's agreement,
     * whose step's row says it. New code is drawn only where `permitted`.
     *
     * @param  Request  $request  The request, for the key New code carries.
     * @param  string  $personId  The person.
     * @param  ?list<SignatureRequest>  $requests  The person's requests, newest first; null where the read gives none.
     * @param  bool  $permitted  Whether the caller may make a request.
     * @param  \DateTimeImmutable  $now  The moment now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return array{panel: ?array{state: CodePanelState, name: string, address: ?string, minutes: int}, words: ?array{steps: list<string>, used: string, ended: string}, newCode: ?array{action: string, key: string, fields: array<string, string>}, close: string, sent: ?string, sentAbout: ?string, live: bool}
     */
    public function of(Request $request, string $personId, ?array $requests, bool $permitted, \DateTimeImmutable $now, \DateTimeZone $zone): array
    {
        $kept = $this->codes->kept(self::SESSION)[$personId] ?? null;
        [$panel, $words] = $this->panel($personId, $kept, $requests);
        $open = ($panel['state'] ?? null) === CodePanelState::Open;
        $newCode = $permitted && $open && $kept !== null
            ? ['action' => $this->urls->route('portal.onboarding.signatureRequests', ['personId' => $personId, ...OnboardingFrom::query($request)]), 'key' => $this->keys->forForm($request, self::CODE_FORM), 'fields' => [self::AGREEMENT => $kept['about']]]
            : null;
        $sent = null;
        $sentAbout = null;
        $sentSeen = false;
        foreach ($requests ?? [] as $signatureRequest) {
            $isOpen = $signatureRequest->status === SignatureRequestStatus::Open;
            if ($sentSeen || $signatureRequest->delivery !== SignatureRequestDelivery::Email) {
                continue;
            }
            $sentSeen = true;
            if ($isOpen && $signatureRequest->createdAt !== null) {
                $sent = self::sentLine($signatureRequest, $now, $zone);
                $sentAbout = $signatureRequest->agreement?->documentId;
            }
        }

        return [
            'panel' => $panel, 'words' => $words, 'newCode' => $newCode,
            'close' => $this->urls->route('portal.onboarding.signingCode.close', ['personId' => $personId, ...OnboardingFrom::query($request)]),
            'sent' => $sent, 'sentAbout' => $sentAbout, 'live' => $open,
        ];
    }

    /**
     * The line of an emailed link: where it went, in part, or that it went to an address typed, when and
     * by whom. "Link sent to s•••@g•••.com at 9:58 by Sample Admin."
     *
     * @param  SignatureRequest  $signatureRequest  The emailed request.
     * @param  \DateTimeImmutable  $now  The moment now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    private static function sentLine(SignatureRequest $signatureRequest, \DateTimeImmutable $now, \DateTimeZone $zone): string
    {
        $to = match (true) {
            $signatureRequest->addressTyped === true => ' to another address',
            $signatureRequest->addressHint !== null && $signatureRequest->addressHint !== '' => ' to '.$signatureRequest->addressHint,
            default => '',
        };
        $when = $signatureRequest->createdAt === null ? '' : ' '.OnboardingWords::when($signatureRequest->createdAt, $now, $zone);

        return 'Link sent'.$to.$when.OnboardingWords::by($signatureRequest->createdBy).'.';
    }

    /**
     * The panel of the code kept for the person, with its lines: open with the address to draw while its
     * secret is kept, signed, or ended. The code is forgotten once the panel has said it was signed or
     * ended, once its secret is no longer kept, or once it is not among the person's requests. Nothing is
     * forgotten where the requests are not given.
     *
     * @param  string  $personId  The person.
     * @param  ?array{id: string, about: string, name: string, secret: ?string, expiresAt: ?int}  $kept  The code kept; null for none.
     * @param  ?list<SignatureRequest>  $requests  The person's requests; null where they are not given.
     * @return array{?array{state: CodePanelState, name: string, address: ?string, minutes: int}, ?array{steps: list<string>, used: string, ended: string}}
     */
    private function panel(string $personId, ?array $kept, ?array $requests): array
    {
        if ($kept === null || $requests === null) {
            return [null, null];
        }
        $found = null;
        foreach ($requests as $signatureRequest) {
            if ($signatureRequest->id === $kept['id']) {
                $found = $signatureRequest;
                break;
            }
        }
        if ($found === null || ($found->status === SignatureRequestStatus::Open && $kept['secret'] === null)) {
            $this->codes->forget(self::SESSION, $personId);

            return [null, null];
        }
        $name = $found->forName !== '' ? $found->forName : $kept['name'];
        $minutes = $found->createdAt === null
            ? self::MINUTES
            : max(1, (int) ceil(($found->expiresAt->getTimestamp() - $found->createdAt->getTimestamp()) / 60));
        $words = ['steps' => self::steps($name, $minutes), 'used' => self::usedWords($name, $found->agreement?->title), 'ended' => self::endedWords($name)];
        if ($found->status === SignatureRequestStatus::Open) {
            return [[
                'state' => CodePanelState::Open, 'name' => $name, 'minutes' => $minutes,
                'address' => $this->urls->route('signing.land', ['request' => $found->id, 'secret' => $kept['secret']]),
            ], $words];
        }
        $this->codes->forget(self::SESSION, $personId);

        return [['state' => $found->status === SignatureRequestStatus::Signed ? CodePanelState::Used : CodePanelState::Ended, 'name' => $name, 'address' => null, 'minutes' => $minutes], $words];
    }
}
