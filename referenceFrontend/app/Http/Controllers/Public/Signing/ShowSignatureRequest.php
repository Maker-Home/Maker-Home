<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Signing;

use App\ApiClient\AgreementSigner;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SignatureRequest;
use App\ApiClient\SignatureRequestStatus;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\AgreementTick;
use App\Support\Portal\VersionBody;
use App\Support\Portal\VersionFiles;
use App\Support\Portal\VersionPdf;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /sign/{signatureRequestId}`: the page a code or a link to sign opens on the person's own
 * phone (docs/design.md AGR-1, AGR-2, AGR-6, AGR-8). It reads the request with what this browser keeps for
 * it alone ({@see SigningCredentials}), never with a signed-in person's token; the request gives the
 * version it asks, with its whole text and how that version is drawn. Its title is the agreement's title,
 * under it whom it is for, the class and its day; then the whole text of that version, drawn as it is
 * drawn ({@see VersionBody}), and the form, which names that same version: the box that says they agree, the full legal name, and Sign. A
 * request signed already, or one that no longer works, says so and draws no form. Straight after the
 * press that signed, the page says it is signed.
 *
 * The page draws a form for each part the agreement takes for its person (`signers`) that is still to
 * sign (`stillToSign`), in that order, each with its own box, name, idempotency key and Sign, sending its
 * `signer`. For a person under 18 the agreement takes two parts, their own and a parent or guardian's,
 * signed in either order through the one request: the page is drawn as a minor's where the request's
 * `signers` holds the guardian's part, and by nothing else. It says so under the title, draws the text
 * once, and says each part signed already, which has no form. The page is the part {@see self::PART},
 * which each Sign redraws in place.
 *
 * Where the browser keeps nothing for the request, the page that says it no longer works, unless the press
 * just before forgot it: then the server's words, with no form. A read the server answers not found, or
 * over its limit, forgets what is kept and leads there too.
 */
final readonly class ShowSignatureRequest
{
    /** The title where no request could be read for the agreement's name. */
    public const string PLAIN_TITLE = 'Sign an agreement';

    /** What the page says where the request was signed already. */
    public const string SIGNED_ALREADY = 'This was signed already.';

    /** What the page says where the request no longer works. */
    public const string ENDED = 'This no longer works. Ask your instructor for a new code.';

    /**
     * The key of a place's values that holds its own words for a request that no longer works, said in
     * place of {@see ENDED} and of the server's refusal of a Sign on such a request: at a tablet's
     * entrance there is no instructor, and the way on is to scan again.
     */
    public const string ENDED_WORDS = 'endedWords';

    /** The key of a place's values that says how the browser may fill the name: `off` on a device people share. */
    public const string NAME_AUTOCOMPLETE = 'nameAutocomplete';

    /** What the box says. */
    public const string AGREE = 'I have read this agreement and I agree to it';

    /** The name's label where the person signs for themselves. */
    public const string NAME_LABEL = 'Your full legal name';

    /** The name's label where a parent or guardian signs. */
    public const string GUARDIAN_NAME_LABEL = 'Your full legal name (parent or guardian)';

    /** The heading of a parent or guardian's form. */
    public const string GUARDIAN_SIGNS = 'A parent or guardian signs';

    /** The part of the page each Sign redraws: what the last press left, the text and the forms. */
    public const string PART = 'signingBody';

    /** How the class's day is written. */
    private const string DAY = 'D j F';

    /**
     * @param  SigningCredentials  $credentials  What this browser keeps for the request.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key the form sends once.
     * @param  AdminFeedback  $feedback  What the press that signed left for the page.
     * @param  OrganizationTime  $time  The class's day on the person's own phone, in the organization's time zone.
     * @param  Session  $sessionStore  What the last press left.
     * @param  UrlGenerator  $urls  The form's address.
     * @param  ShowSigningNotWorking  $notWorkingPage  The page that says it no longer works, drawn at the request's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private SigningCredentials $credentials,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private AdminFeedback $feedback,
        private OrganizationTime $time,
        private Session $sessionStore,
        private UrlGenerator $urls,
        private ShowSigningNotWorking $notWorkingPage,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the key of a form refused.
     * @param  string  $signatureRequestId  The request.
     */
    public function __invoke(Request $request, string $signatureRequestId): Response|RedirectResponse
    {
        return $this->draw($request, $signatureRequestId, SigningPlace::phone($this->credentials, $this->time, $this->urls, $signatureRequestId));
    }

    /**
     * The page, at the place it is signed: read with what the browser keeps there, its forms sending
     * where that place says, drawn in that place's view.
     *
     * @param  Request  $request  The request, for the key of a form refused.
     * @param  string  $signatureRequestId  The request.
     * @param  SigningPlace  $place  Where it is signed.
     */
    public function draw(Request $request, string $signatureRequestId, SigningPlace $place): Response|RedirectResponse
    {
        $faults = FormFaults::fromSession($this->sessionStore);
        $credential = $place->keeper->for($signatureRequestId);
        if ($credential === null) {
            return $this->afterPress($faults, $place);
        }
        $read = $credential->api->readSignatureRequest($signatureRequestId, $credential->secret);
        if ($read instanceof Refusal) {
            $shown = $this->refusals->forPerson($read, 'readSignatureRequest');
            if (in_array($shown->knownCode(), [RefusalCode::NotFound, RefusalCode::OverLimit], true)) {
                $place->keeper->forget($signatureRequestId);

                return $this->notWorking($place);
            }

            return $this->page(['heading' => ['title' => self::PLAIN_TITLE, 'for' => null, 'forName' => null], 'readRefusal' => $shown], $faults, $place);
        }
        $minor = in_array(AgreementSigner::Guardian, $read->signers, true);
        $values = ['heading' => self::heading($read, $place->time->zone()), 'minor' => $minor, 'done' => $faults->done];
        $agreement = $read->agreement;
        if ($read->status === SignatureRequestStatus::Signed || ($read->status === SignatureRequestStatus::Open && $read->stillToSign === [])) {
            return $this->page([...$values, 'state' => self::SIGNED_ALREADY], $faults, $place);
        }
        if ($read->status !== SignatureRequestStatus::Open || $agreement === null) {
            return $this->page([...$values, 'state' => self::endedWords($place) ?? self::ENDED], $faults, $place);
        }

        return $this->page([
            ...$values,
            'text' => VersionBody::of($agreement->body, $agreement->bodyFormat, VersionFiles::ids($agreement->files), $agreement->pdf === null ? null : VersionPdf::of($agreement->documentId, $agreement->versionNumber, $agreement->title, $agreement->pdf, true)),
            'files' => VersionFiles::byId($agreement->files),
            'address' => VersionFiles::url($agreement->documentId, $agreement->versionNumber),
            'signForm' => [
                'action' => $place->sign,
                'documentId' => $agreement->documentId,
                'versionNumber' => (string) $agreement->versionNumber,
            ],
            'parts' => $this->parts($request, $read, $minor),
            'signedParts' => $minor ? self::signedParts($read) : [],
        ], $faults, $place);
    }

    /**
     * The forms the page draws, in order, one for each part the agreement takes (`signers`) that is still
     * to sign: for an adult the one form with no heading of its own; for a person under 18 "{name} signs"
     * with the person's own label, then "A parent or guardian signs" with the guardian's. Each carries its
     * own idempotency key.
     *
     * @param  Request  $request  The request, for the key of a form refused.
     * @param  SignatureRequest  $read  The request, as read.
     * @param  bool  $minor  Whether the agreement takes a parent or guardian's part, as the request says.
     * @return list<array{signer: string, form: string, title: ?string, label: string, key: string}>
     */
    private function parts(Request $request, SignatureRequest $read, bool $minor): array
    {
        $parts = [];
        foreach ($read->signers as $signer) {
            if (! in_array($signer, $read->stillToSign, true)) {
                continue;
            }
            if ($signer === AgreementSigner::Person) {
                $parts[] = ['signer' => AgreementSigner::Person->value, 'form' => SignSignatureRequest::FORM, 'title' => $minor ? $read->forName.' signs' : null,
                    'label' => self::NAME_LABEL, 'key' => $this->keys->forForm($request, SignSignatureRequest::FORM)];
            } elseif ($signer === AgreementSigner::Guardian) {
                $parts[] = ['signer' => AgreementSigner::Guardian->value, 'form' => SignSignatureRequest::GUARDIAN_FORM, 'title' => self::GUARDIAN_SIGNS,
                    'label' => self::GUARDIAN_NAME_LABEL, 'key' => $this->keys->forForm($request, SignSignatureRequest::GUARDIAN_FORM)];
            }
        }

        return $parts;
    }

    /**
     * A line for each part the agreement takes (`signers`) that is signed already, as a minor's page says
     * it: "✓ Sample Child signed." or "✓ A parent or guardian signed.", each followed,
     * while the other part waits, by who signs now ({@see nextLine()}).
     *
     * @param  SignatureRequest  $read  The request, as read.
     * @return list<string>
     */
    private static function signedParts(SignatureRequest $read): array
    {
        $lines = [];
        foreach ($read->signers as $signer) {
            if (in_array($signer, $read->stillToSign, true)) {
                continue;
            }
            $line = $signer === AgreementSigner::Guardian ? self::guardianSignedLine() : self::personSignedLine($read->forName);
            $next = $read->stillToSign[0] ?? null;
            $lines[] = $next instanceof AgreementSigner ? $line.' '.self::nextLine($next, $read->forName) : $line;
        }

        return $lines;
    }

    /**
     * The line that says the person's own part is signed: "✓ Sample Child signed."
     *
     * @param  string  $name  The person's display name.
     */
    public static function personSignedLine(string $name): string
    {
        return '✓ '.$name.' signed.';
    }

    /**
     * Who signs now, while one part of a minor's agreement waits: "Now a parent or guardian signs." or "Now
     * Sample Child signs."
     *
     * @param  AgreementSigner  $signer  The part still to sign.
     * @param  string  $name  The person's display name.
     */
    public static function nextLine(AgreementSigner $signer, string $name): string
    {
        return $signer === AgreementSigner::Guardian ? 'Now a parent or guardian signs.' : 'Now '.$name.' signs.';
    }

    /**
     * The line that says a parent or guardian's part is signed: "✓ A parent or guardian signed."
     */
    public static function guardianSignedLine(): string
    {
        return '✓ A parent or guardian signed.';
    }

    /**
     * The line under the title for a person under 18: "For Sample Child. Sample Child signs, and a parent
     * or guardian signs."
     *
     * @param  string  $name  The person's display name.
     */
    public static function minorLine(string $name): string
    {
        return 'For '.$name.'. '.$name.' signs, and a parent or guardian signs.';
    }

    /**
     * The words at the head of the page: the agreement's name, and whom it is for with the class and its
     * day, "For Sample Person · Sample class, Wed 18 November", in the organization's time zone; for a
     * request made for a person at onboarding, which has no class, "For Sample Person" alone.
     *
     * @param  SignatureRequest  $request  The request, as the server answered it.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return array{title: string, for: string, forName: string}
     */
    public static function heading(SignatureRequest $request, \DateTimeZone $zone): array
    {
        return [
            'title' => $request->agreement->title ?? self::PLAIN_TITLE,
            'forName' => $request->forName,
            'for' => $request->session === null ? 'For '.$request->forName : 'For '.$request->forName.' · '.$request->session->title.', '.$request->session->startsAt->setTimezone($zone)->format(self::DAY),
        ];
    }

    /**
     * The page where the browser keeps nothing for the request: straight after the press that signed, that
     * it is signed; straight after a press refused in a way that forgot the code or link, the server's
     * words with no form; otherwise the page that says it no longer works.
     *
     * @param  FormFaults  $faults  What the last press left.
     * @param  SigningPlace  $place  Where it is signed.
     */
    private function afterPress(FormFaults $faults, SigningPlace $place): Response|RedirectResponse
    {
        $signed = $this->feedback->kept(SignSignatureRequest::SIGNED);
        if ($faults->done !== null && is_string($signed['title'] ?? null)) {
            return $this->page(['heading' => ['title' => $signed['title'], 'for' => $signed['for'] ?? null, 'forName' => null], 'done' => $faults->done], new FormFaults, $place);
        }
        if ($faults->refusalFor(SignSignatureRequest::FORM) !== null || $faults->refusalFor(SignSignatureRequest::GUARDIAN_FORM) !== null) {
            return $this->page(['heading' => ['title' => ShowSigningNotWorking::TITLE, 'for' => null, 'forName' => null]], $faults, $place);
        }

        return $this->notWorking($place);
    }

    /**
     * What a code or link that no longer works is answered with: on the phone, the page that says so, at
     * the request's own address; elsewhere, where that place leads.
     *
     * @param  SigningPlace  $place  Where it is signed.
     */
    private function notWorking(SigningPlace $place): Response|RedirectResponse
    {
        return $place->notWorking === null ? ($this->notWorkingPage)() : new RedirectResponse($place->notWorking, 303);
    }

    /**
     * A place's own words for a request that no longer works.
     *
     * @param  SigningPlace  $place  Where it is signed.
     * @return ?string Null where the place has none.
     */
    private static function endedWords(SigningPlace $place): ?string
    {
        $words = $place->values[self::ENDED_WORDS] ?? null;

        return is_string($words) && $words !== '' ? $words : null;
    }

    /**
     * A refusal of a Sign as the place says it: the server's refusal of a request that no longer works in
     * the place's own words where it has them, and any other as it came.
     *
     * @param  ShownRefusal  $refusal  The refusal.
     * @param  SigningPlace  $place  Where it is signed.
     */
    private static function inPlaceWords(ShownRefusal $refusal, SigningPlace $place): ShownRefusal
    {
        $words = self::endedWords($place);

        return $words === null || $refusal->knownCode() !== RefusalCode::SignatureRequestRefused ? $refusal : new ShownRefusal($refusal->code, $words);
    }

    /**
     * The page, which keeps nothing.
     *
     * @param  array<string, mixed>  $values  What the view draws.
     * @param  FormFaults  $faults  What the last press left.
     * @param  SigningPlace  $place  Where it is signed, whose view draws it.
     */
    private function page(array $values, FormFaults $faults, SigningPlace $place): Response
    {
        $drawn = array_column(is_array($values['parts'] ?? null) ? $values['parts'] : [], 'form');
        $refusal = $faults->refusal !== null && $faults->form !== null && ! in_array($faults->form, $drawn, true)
            && in_array($faults->form, [SignSignatureRequest::FORM, SignSignatureRequest::GUARDIAN_FORM], true) ? $faults->refusal : null;

        return new Response($this->views->make($place->view, [
            'heading' => ['title' => self::PLAIN_TITLE, 'for' => null, 'forName' => null],
            'minor' => false,
            'parts' => [],
            'signedParts' => [],
            'state' => null,
            'done' => null,
            'readRefusal' => null,
            'text' => null,
            'files' => [],
            'address' => null,
            'signForm' => null,
            'textLinks' => true,
            self::NAME_AUTOCOMPLETE => 'name',
            'faults' => $faults,
            'topRefusal' => $refusal === null || self::atFieldsAlone($refusal) ? null : self::inPlaceWords($refusal->withoutFields([AgreementTick::FIELD, SignSignatureRequest::NAME_FIELD]), $place),
            ...$place->values,
            ...$values,
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }

    /**
     * Whether a refusal of a form is said at its fields alone: the box or the name left empty.
     *
     * @param  ShownRefusal  $refusal  The refusal.
     */
    public static function atFieldsAlone(ShownRefusal $refusal): bool
    {
        return $refusal->code === RefusalCode::InvalidArgument->value && $refusal->fields !== []
            && array_diff_key($refusal->fields, [AgreementTick::FIELD => true, SignSignatureRequest::NAME_FIELD => true]) === [];
    }
}
