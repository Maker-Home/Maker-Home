<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ChangeDocumentRequest;
use App\ApiClient\ChangeDocumentRequestAudience;
use App\ApiClient\ChangeDocumentRequestAudienceSet;
use App\ApiClient\CreateCertificationDocumentRequest;
use App\ApiClient\CreateCertificationDocumentRequestAudience;
use App\ApiClient\CreateDocumentRequest;
use App\ApiClient\CreateDocumentRequestAudience;
use App\ApiClient\Document;
use App\ApiClient\DocumentBodyFormat;
use App\ApiClient\Omitted;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\PublishDocumentVersionRequest;
use App\ApiClient\RefusalCode;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * What the document forms hold (docs/design.md CNT-1, CNT-7, AGR-1): its title, its description, which Change
 * sets on the document and which writes no version, where it differs, and its text, which Edit publishes
 * as a new version, or, where Edit's Type is PDF, its title and a PDF in place of the text; who can read it, chosen from the audiences the forms offer ({@see DocumentWords::AUDIENCES})
 * with the plan, the role or the certification that a choice of one names, which Change sets on the
 * document; and, for a new document, whether it is shown in the menu. The text's line ends are sent as
 * line feeds. A choice of one plan, role or certification with none chosen cannot be sent at all, so it is
 * answered here as the API answers a malformed field, on that field; the API judges everything else. A
 * version is sent only where the title or the text differs from the document as it stands, and an
 * audience only where it differs, so an audience left as it was is not sent again, even where it names a
 * role since retired.
 *
 * A document that is a link (CNT-7) is made with Type Link, its title and a web address in place of the
 * text, and a version of it is its title and its web address alone, since a link stays a link: the Type
 * sent is not read for a document that is a link, and Link sent for any other document is not one.
 */
final readonly class DocumentInput
{
    /** The field of the title. */
    public const string TITLE = 'title';

    /** The field of the description, as the operations name it. */
    public const string DESCRIPTION = 'description';

    /** The field of the text, as the operations name it. */
    public const string BODY = 'body';

    /** The field of the audience chosen, one of the keys of {@see DocumentWords::AUDIENCES}. */
    public const string AUDIENCE = 'audience';

    /** The field of the plan chosen, for an audience on one plan. */
    public const string PLAN = 'planId';

    /** The field of the role chosen, for an audience of one role's holders. */
    public const string ROLE = 'roleId';

    /** The field of the certification chosen, for an audience of one certification's holders. */
    public const string CERTIFICATION = 'certificationId';

    /** The field of the tick that shows a new document in the menu: "1" ticked, "0" from the hidden field before it. */
    public const string IN_MENU = 'inMenu';

    /** The field of the Preview button: sent, the form is drawn again with the text as members see it. */
    public const string PREVIEW = 'preview';

    /** The field of the record an audience names, as the operations name it in a refusal. */
    public const string RECORD_FIELD = 'audience.recordId';

    /** The field of the Type, {@see TEXT}, {@see PDF} or {@see LINK}: whether the version is written as text, given as a PDF, or a new document is a link. */
    public const string BODY_TYPE = 'bodyType';

    /** The Type of a version written as text. */
    public const string TEXT = 'text';

    /** The Type of a version given as a PDF, and the field of the PDF file chosen. */
    public const string PDF = 'pdf';

    /** The Type of a new document that is a link: a title and a web address. */
    public const string LINK = 'link';

    /** The field of a link's web address, as the operations name it. */
    public const string LINK_ADDRESS = 'linkUrl';

    /** The field of the PDF, as the operation names it in a refusal. */
    public const string PDF_BASE64 = 'pdfBase64';

    /**
     * @param  string  $title  The title typed.
     * @param  string  $body  The text typed, its lines ended by line feeds.
     * @param  string  $audience  The audience chosen.
     * @param  string  $planId  The plan chosen, or empty.
     * @param  string  $roleId  The role chosen, or empty.
     * @param  string  $certificationId  The certification chosen, or empty.
     * @param  bool  $inMenu  Whether a new document is to be shown in the menu.
     * @param  string  $bodyType  The Type: {@see TEXT}, {@see PDF} for a version given as a PDF, or {@see LINK} for a link.
     * @param  string  $linkUrl  The web address typed, for a link; empty for any other.
     * @param  string  $description  The description typed; empty for none.
     */
    public function __construct(
        public string $title,
        public string $body,
        public string $audience,
        public string $planId,
        public string $roleId,
        public string $certificationId,
        public bool $inMenu,
        public string $bodyType = self::TEXT,
        public string $linkUrl = '',
        public string $description = '',
    ) {}

    /**
     * The form as it was sent.
     *
     * @param  Request  $request  The form.
     */
    public static function fromRequest(Request $request): self
    {
        return new self(
            FormInput::text($request, self::TITLE),
            str_replace(["\r\n", "\r"], "\n", FormInput::text($request, self::BODY)),
            FormInput::text($request, self::AUDIENCE),
            FormInput::text($request, self::PLAN),
            FormInput::text($request, self::ROLE),
            FormInput::text($request, self::CERTIFICATION),
            FormInput::text($request, self::IN_MENU) === '1',
            match (FormInput::text($request, self::BODY_TYPE)) {
                self::PDF => self::PDF,
                self::LINK => self::LINK,
                default => self::TEXT,
            },
            FormInput::text($request, self::LINK_ADDRESS),
            FormInput::text($request, self::DESCRIPTION),
        );
    }

    /**
     * The forms as a document stands: what Edit and Change start from, Type at PDF where the version it
     * stands at is given as a PDF, and at Link, with its address, for a document that is a link.
     *
     * @param  Document  $document  The document.
     */
    public static function fromDocument(Document $document): self
    {
        $choice = DocumentWords::choiceOf($document->audience);
        $recordId = $document->audience === null ? '' : ($document->audience->record->id ?? '');

        return new self($document->title, $document->body ?? '', $choice,
            $choice === PeopleSetKey::OnPlan->value ? $recordId : '',
            $choice === PeopleSetKey::RoleHolders->value ? $recordId : '',
            $choice === PeopleSetKey::CertificationHolders->value ? $recordId : '',
            $document->inMenu, $document->linkUrl !== null ? self::LINK : ($document->bodyFormat === DocumentBodyFormat::Pdf ? self::PDF : self::TEXT),
            $document->linkUrl ?? '', $document->description);
    }

    /**
     * An empty form, for a new document: for members in good standing until another audience is chosen, and
     * shown in the menu until the tick is taken off.
     */
    public static function blank(): self
    {
        return new self('', '', PeopleSetKey::GoodStanding->value, '', '', '', true);
    }

    /**
     * An empty form, for a new document of a certification (createCertificationDocument): for the holders
     * of the certification until another audience is chosen. It asks nothing of the menu, since the server
     * makes such a document not in the menu.
     *
     * @param  string  $certificationId  The certification's id.
     */
    public static function forCertification(string $certificationId): self
    {
        return new self('', '', PeopleSetKey::CertificationHolders->value, '', '', $certificationId, false);
    }

    /**
     * The same form with the menu's tick at a value of its own: a document's own, where the form sent no tick.
     *
     * @param  bool  $inMenu  Whether it is shown in the menu.
     */
    public function withInMenu(bool $inMenu): self
    {
        return new self($this->title, $this->body, $this->audience, $this->planId, $this->roleId, $this->certificationId, $inMenu, $this->bodyType, $this->linkUrl, $this->description);
    }

    /**
     * Whether the form was sent with Preview, to be drawn again, and not to be saved.
     *
     * @param  Request  $request  The form.
     */
    public static function previewing(Request $request): bool
    {
        return FormInput::sent($request, self::PREVIEW) !== null;
    }

    /**
     * The new document, as createDocument takes it, with whether it is shown in the menu: its text, or, with
     * Type Link, its web address in place of the text.
     *
     * @return CreateDocumentRequest|ShownRefusal `invalidArgument`, on the plan, the role or the certification, for
     *                                            one of them chosen as the audience with none named.
     */
    public function toCreate(): CreateDocumentRequest|ShownRefusal
    {
        $audience = $this->audience();
        if ($audience instanceof ShownRefusal) {
            return $audience;
        }

        $link = $this->bodyType === self::LINK;

        return new CreateDocumentRequest(title: $this->title, description: $this->sentDescription(),
            audience: $audience === null ? null : new CreateDocumentRequestAudience(ChangeDocumentRequestAudienceSet::from($audience[0]->value), $audience[1] ?? Omitted::Field),
            body: $link ? Omitted::Field : $this->body, linkUrl: $link ? $this->linkUrl : Omitted::Field, inMenu: $this->inMenu);
    }

    /**
     * The new document of a certification, as createCertificationDocument takes it: its title, its text and
     * who can read it.
     *
     * @return CreateCertificationDocumentRequest|ShownRefusal `invalidArgument`, on the plan, the role or the
     *                                                         certification, for one of them chosen as the
     *                                                         audience with none named.
     */
    public function toCertificationDocument(): CreateCertificationDocumentRequest|ShownRefusal
    {
        $audience = $this->audience();
        if ($audience instanceof ShownRefusal) {
            return $audience;
        }

        return new CreateCertificationDocumentRequest(title: $this->title, description: $this->sentDescription(), body: $this->body,
            audience: $audience === null ? null : new CreateCertificationDocumentRequestAudience(ChangeDocumentRequestAudienceSet::from($audience[0]->value), $audience[1] ?? Omitted::Field));
    }

    /**
     * The new version of a document, as publishDocumentVersion takes it: the title and the text whole, where
     * either differs from the document as it stands, or where it stands at a PDF; for an agreement, the day by which everyone must sign it
     * again, where one is given. The version it was drawn from goes as the document's tag, beside it. For a
     * document that is a link, the title and the web address alone, where either differs.
     *
     * @param  Document  $document  The document as it stands.
     * @param  ?string  $signAgainBy  The day everyone who signed an earlier version must sign this one by; null for none.
     * @return ?PublishDocumentVersionRequest Null where neither differs from a document written as text or a link.
     */
    public function toVersion(Document $document, ?string $signAgainBy = null): ?PublishDocumentVersionRequest
    {
        if ($document->linkUrl !== null) {
            return $this->title === $document->title && $this->linkUrl === $document->linkUrl ? null
                : new PublishDocumentVersionRequest(title: $this->title, linkUrl: $this->linkUrl);
        }
        if ($document->bodyFormat !== DocumentBodyFormat::Pdf && $this->title === $document->title && rtrim($this->body, "\n") === rtrim($document->body ?? '', "\n")) {
            return null;
        }

        return new PublishDocumentVersionRequest(title: $this->title, body: $this->body, signAgainBy: $signAgainBy ?? Omitted::Field);
    }

    /**
     * The new version of an agreement given as a PDF, as publishDocumentVersion takes it: the title, and the
     * PDF's bytes in base64 (the standard alphabet, padded) in place of the text, encoded here once; the day
     * by which everyone must sign it again, where one is given. It is always sent: the API answers a PDF and
     * a title that are the document's as it stands with the version it stands at.
     *
     * @param  string  $bytes  The PDF's bytes, as the file chosen holds them.
     * @param  ?string  $signAgainBy  The day everyone who signed an earlier version must sign this one by; null for none.
     */
    public function toPdfVersion(string $bytes, ?string $signAgainBy = null): PublishDocumentVersionRequest
    {
        return new PublishDocumentVersionRequest(title: $this->title, pdfBase64: base64_encode($bytes), signAgainBy: $signAgainBy ?? Omitted::Field);
    }

    /**
     * The change of who can read a document, as changeDocument takes it, with the audience alone, where the
     * audience chosen differs from the document's.
     *
     * @param  Document  $document  The document as it stands.
     * @return ChangeDocumentRequest|ShownRefusal|null Null where it does not differ; `invalidArgument`, on the plan,
     *                                                 the role or the certification, for one of them chosen
     *                                                 with none named.
     */
    public function toAudience(Document $document): ChangeDocumentRequest|ShownRefusal|null
    {
        $audience = $this->audience();
        if ($audience instanceof ShownRefusal) {
            return $audience;
        }
        $now = $document->audience === null ? null : [$document->audience->set, $document->audience->record?->id];
        $sameAudience = $audience === null ? $now === null : $now !== null && $now[0] === $audience[0] && $now[1] === ($audience[1] ?? null);
        if ($sameAudience) {
            return null;
        }

        return new ChangeDocumentRequest(audience: $audience === null ? null : new ChangeDocumentRequestAudience(ChangeDocumentRequestAudienceSet::from($audience[0]->value), $audience[1] ?? Omitted::Field));
    }

    /**
     * The description to send to changeDocument, where it differs from the document's, as the server keeps it,
     * without the spaces at its ends; empty clears it.
     *
     * @param  Document  $document  The document as it stands.
     * @return ?string Null where it does not differ.
     */
    public function toDescription(Document $document): ?string
    {
        $typed = trim($this->description);

        return $typed === $document->description ? null : $typed;
    }

    /**
     * The description a new document is made with: left out where none was typed.
     */
    private function sentDescription(): string|Omitted
    {
        $typed = trim($this->description);

        return $typed === '' ? Omitted::Field : $typed;
    }

    /**
     * The audience chosen, as a set and the record it names.
     *
     * @return array{0: PeopleSetKey, 1: ?string}|ShownRefusal|null Null for everyone.
     */
    private function audience(): array|ShownRefusal|null
    {
        if ($this->audience === DocumentWords::EVERYONE) {
            return null;
        }
        $set = PeopleSetKey::tryFrom($this->audience);
        if ($set === null || ChangeDocumentRequestAudienceSet::tryFrom($set->value) === null) {
            return new ShownRefusal(RefusalCode::InvalidArgument->value, 'Choose who can read the document.', [self::AUDIENCE => 'Choose one of the audiences.']);
        }

        return match ($set) {
            PeopleSetKey::OnPlan => $this->planId !== '' ? [$set, $this->planId]
                : new ShownRefusal(RefusalCode::InvalidArgument->value, 'Choose the plan whose members can read the document.', [self::RECORD_FIELD => 'Choose a plan.']),
            PeopleSetKey::RoleHolders => $this->roleId !== '' ? [$set, $this->roleId]
                : new ShownRefusal(RefusalCode::InvalidArgument->value, 'Choose the role whose holders can read the document.', [self::RECORD_FIELD => 'Choose a role.']),
            PeopleSetKey::CertificationHolders => $this->certificationId !== '' ? [$set, $this->certificationId]
                : new ShownRefusal(RefusalCode::InvalidArgument->value, 'Choose the certification whose holders can read the document.', [self::RECORD_FIELD => 'Choose a certification.']),
            default => [$set, null],
        };
    }
}
