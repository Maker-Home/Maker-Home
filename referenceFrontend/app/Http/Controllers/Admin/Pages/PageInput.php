<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Pages;

use App\ApiClient\ChangeDocumentRequest;
use App\ApiClient\ChangeDocumentRequestAudience;
use App\ApiClient\ChangeDocumentRequestAudienceSet;
use App\ApiClient\CreateDocumentRequest;
use App\ApiClient\CreateDocumentRequestAudience;
use App\ApiClient\Document;
use App\ApiClient\DocumentAudience;
use App\ApiClient\Omitted;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\PublishDocumentVersionRequest;
use App\ApiClient\RefusalCode;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * What the page form holds (docs/design.md CNT-1): its title, its text, and who it is shown to, chosen
 * from the audiences the form offers ({@see PageWords::AUDIENCES}) with the plan or the role that a
 * choice of one names. The text's line ends are sent as line feeds. A choice of one plan or one role with
 * none chosen cannot be sent at all, so it is answered here as the API answers a malformed field, on that
 * field; the API judges everything else. A change sends only what differs from the page as it stands: a
 * new title or text as a new version, whole, and an audience apart from it, so an audience left as it was is
 * not sent again, even where it names a role since retired.
 */
final readonly class PageInput
{
    /** The field of the title. */
    public const string TITLE = 'title';

    /** The field of the text, as the operations name it. */
    public const string BODY = 'body';

    /** The field of the audience chosen, one of the keys of {@see PageWords::AUDIENCES}. */
    public const string AUDIENCE = 'audience';

    /** The field of the plan chosen, for an audience on one plan. */
    public const string PLAN = 'planId';

    /** The field of the role chosen, for an audience of one role's holders. */
    public const string ROLE = 'roleId';

    /** The field of the version the form was drawn from. */
    public const string FROM_VERSION = 'fromVersion';

    /** The field of the Preview button: sent, the form is drawn again with the text as members see it. */
    public const string PREVIEW = 'preview';

    /** The field of the record an audience names, as the operations name it in a refusal. */
    public const string RECORD_FIELD = 'audience.recordId';

    /**
     * @param  string  $title  The title typed.
     * @param  string  $body  The text typed, its lines ended by line feeds.
     * @param  string  $audience  The audience chosen.
     * @param  string  $planId  The plan chosen, or empty.
     * @param  string  $roleId  The role chosen, or empty.
     */
    public function __construct(
        public string $title,
        public string $body,
        public string $audience,
        public string $planId,
        public string $roleId,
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
        );
    }

    /**
     * The form as a page stands: what the form starts from when it changes one.
     *
     * @param  Document  $page  The page.
     */
    public static function fromPage(Document $page): self
    {
        $choice = PageWords::choiceOf($page->audience);
        $recordId = $page->audience === null ? '' : ($page->audience->recordId ?? '');

        return new self($page->title, $page->body ?? '', $choice, $choice === PeopleSetKey::OnPlan->value ? $recordId : '', $choice === PeopleSetKey::RoleHolders->value ? $recordId : '');
    }

    /**
     * An empty form, for a new page: shown to members in good standing until another audience is chosen.
     */
    public static function blank(): self
    {
        return new self('', '', PeopleSetKey::GoodStanding->value, '', '');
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
     * The new page, as createDocument takes it.
     *
     * @return CreateDocumentRequest|ShownRefusal `malformed`, on the plan or the role, for one of them chosen
     *                                            as the audience with none named.
     */
    public function toCreate(): CreateDocumentRequest|ShownRefusal
    {
        $audience = $this->audience();
        if ($audience instanceof ShownRefusal) {
            return $audience;
        }

        return new CreateDocumentRequest($this->title, $this->body, $audience === null ? null : new CreateDocumentRequestAudience(ChangeDocumentRequestAudienceSet::from($audience[0]->value), $audience[1] ?? Omitted::Field));
    }

    /**
     * The new version of a page, as publishDocumentVersion takes it: the title and the text whole, where either
     * differs from the page as it stands, and the version the form was drawn from, so that a version saved
     * meanwhile by someone else is refused and not overwritten.
     *
     * @param  Document  $page  The page as it stands.
     * @param  int  $fromVersion  The version the form was drawn from.
     * @return ?PublishDocumentVersionRequest Null where neither differs.
     */
    public function toVersion(Document $page, int $fromVersion): ?PublishDocumentVersionRequest
    {
        if ($this->title === $page->title && rtrim($this->body, "\n") === rtrim($page->body ?? '', "\n")) {
            return null;
        }

        return new PublishDocumentVersionRequest($this->title, $this->body, $fromVersion);
    }

    /**
     * The change of who can see a page, as changeDocument takes it, where the audience chosen differs from the
     * page's.
     *
     * @param  Document  $page  The page as it stands.
     * @return ChangeDocumentRequest|ShownRefusal|null Null where it does not differ; `malformed`, on the plan or
     *                                                 the role, for one of them chosen with none named.
     */
    public function toChange(Document $page): ChangeDocumentRequest|ShownRefusal|null
    {
        $audience = $this->audience();
        if ($audience instanceof ShownRefusal) {
            return $audience;
        }
        $now = $page->audience === null ? null : [$page->audience->set, $page->audience->recordId];
        $sameAudience = $audience === null ? $now === null : $now !== null && $now[0] === $audience[0] && $now[1] === ($audience[1] ?? null);
        if ($sameAudience) {
            return null;
        }

        return new ChangeDocumentRequest($audience === null ? null : new ChangeDocumentRequestAudience(ChangeDocumentRequestAudienceSet::from($audience[0]->value), $audience[1] ?? Omitted::Field));
    }

    /**
     * Whether a new audience plainly widens a page's: it holds everyone the old one holds. The form knows this
     * only of everyone, which holds every set; of two sets it cannot tell, since who is in each is the server's
     * to say, so no other change counts as widening.
     *
     * @param  ?DocumentAudience  $now  The page's audience; null for everyone.
     * @param  ChangeDocumentRequestAudience|null|Omitted  $new  The audience sent; null for everyone.
     */
    public static function widens(?DocumentAudience $now, ChangeDocumentRequestAudience|null|Omitted $new): bool
    {
        return $new === null && $now !== null;
    }

    /**
     * The audience chosen, as a set and the record it names.
     *
     * @return array{0: PeopleSetKey, 1: ?string}|ShownRefusal|null Null for everyone.
     */
    private function audience(): array|ShownRefusal|null
    {
        if ($this->audience === PageWords::EVERYONE) {
            return null;
        }
        $set = PeopleSetKey::tryFrom($this->audience);
        if ($set === null || ChangeDocumentRequestAudienceSet::tryFrom($set->value) === null) {
            return new ShownRefusal(RefusalCode::Malformed->value, 'Choose who can see the page.', [self::AUDIENCE => 'Choose one of the audiences.']);
        }

        return match ($set) {
            PeopleSetKey::OnPlan => $this->planId !== '' ? [$set, $this->planId]
                : new ShownRefusal(RefusalCode::Malformed->value, 'Choose the plan whose members can see the page.', [self::RECORD_FIELD => 'Choose a plan.']),
            PeopleSetKey::RoleHolders => $this->roleId !== '' ? [$set, $this->roleId]
                : new ShownRefusal(RefusalCode::Malformed->value, 'Choose the role whose holders can see the page.', [self::RECORD_FIELD => 'Choose a role.']),
            default => [$set, null],
        };
    }
}
