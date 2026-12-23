<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\AgreementRequiredFor;
use App\ApiClient\ApiClient;
use App\ApiClient\ChangeDocumentRequest;
use App\ApiClient\Document;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SetDocumentSigningRequest;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/documents/{documentId}`: the Save of a document's page, which is its form, and back to its
 * page, keeping the list it was opened from (CNT-1, CNT-4, CNT-7, AGR-1, AGR-3, API-26).
 *
 * The document is read first, and each part of what was typed is sent only where the page drew it open for
 * this person and it differs from the document as it stands: a group drawn disabled is not sent, and a
 * change of one posted anyway by a person not allowed it is answered as its disabled control would be,
 * before anything is sent. A form sent with nothing changed calls nothing. Its calls go in one order, each
 * with the version tag the call before it answered, the first with the tag the form holds: the tick It
 * must be signed taken off an agreement, first; then its title and text, or its title and web address,
 * published as its next version with the idempotency key the form carries, so a second press publishes no
 * second version, never on an agreement, whose next version is published on a page of its own, and a text
 * nobody changed sent exactly as loaded, so it publishes no version; then its description, who can read it
 * and whether it is in the menu, one call with each only where it changed, which writes no version; and
 * the tick put on, or its terms changed, last, so people are asked to sign the document as it then stands,
 * for whoever then can read it. The first and the last are never both sent. A plan, a role or a
 * certification chosen with none named, and a yes to expiring signatures with no whole number, are refused
 * on their fields before anything is sent. A refusal of a signing call stands at the tick, or at Days
 * where the server names it, in the server's words; any other at the field the server names, or over the
 * form. A refusal with nothing saved comes back with what was typed and the tag it was sent with: after
 * "someone changed this since you opened it" the page offers Open the current version. A Save with nothing
 * to send over a tag the document does not have now (a field it drew open closed since, as signing turned
 * on by another, or the document deleted) is answered the same way, with what was typed kept, never as no
 * change. A refusal of a later call after an earlier one saved comes back with the line that says what was
 * saved, what was typed, so the text is never lost, the tag read afresh, and a new idempotency key where a
 * version was published, since that version took the one sent. Sent with Preview, nothing is changed: the
 * page is drawn again with what was typed and the tag it was sent with, the head marked as holding
 * changes, and the text shown as members will read it.
 */
final readonly class ChangeDocument
{
    /** What a person reads where nothing is to be sent and the document changed since the page was drawn, in the server's words for `changedSinceRead`. */
    public const string CHANGED_SINCE = 'Someone changed this since you opened it. Open it again and make your change there.';

    /**
     * @param  UrlGenerator  $urls  The document's page.
     * @param  DocumentScreen  $screen  Which fields of the page are open to the person.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private DocumentScreen $screen,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * Send it, or preview it.
     *
     * @param  Request  $request  The form: the title, the text or the web address, who can read it, the menu's tick, the signing group, the tag it holds and the idempotency key.
     * @param  string  $documentId  The document's id, from the path.
     */
    public function __invoke(Request $request, string $documentId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.documents.show', ['documentId' => $documentId, ...ShowDocument::fromList($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeDocument', DocumentForm::FORM, $backTo);
        }
        if (DocumentInput::previewing($request)) {
            $this->outcome->keep(ShowDocument::PREVIEWED, ['shown' => '1']);

            return $this->outcome->shownAgain($request, DocumentForm::FORM, $backTo);
        }
        $document = $this->api->readDocument($documentId);
        if ($document instanceof Refusal) {
            return $this->outcome->refused($request, $document, 'readDocument', DocumentForm::FORM, $backTo);
        }
        $open = $this->screen->fieldsOpen($document);
        $input = DocumentInput::fromRequest($request);
        // Judged only against the version the page was drawn from: over a document changed since, which fields were drawn open is not known, and the save answers as below.
        if ($etag === $document->etag && $this->postedWithoutPermission($request, $document, $input)) {
            return $this->outcome->notPermitted($request, DocumentForm::FORM, $backTo);
        }
        $agreement = $document->signing !== null;
        $clear = $open['clear'] && $request->exists(AgreementInput::SIGNED) && FormInput::text($request, AgreementInput::SIGNED) !== '1';
        $version = $open['publish'] && $request->exists(DocumentInput::TITLE) ? $input->toVersion($document) : null;
        $change = $this->changeOf($request, $document, $input, $open);
        if ($change instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $change, DocumentForm::FORM, $backTo);
        }
        $set = $clear ? null : $this->signingOf($request, $document, $open['set']);
        if ($set instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $set, DocumentForm::FORM, $backTo);
        }
        $count = count(array_filter([$clear, $version !== null, $change !== null, $set !== null]));
        if ($count === 0) {
            // A field the page drew open may have closed since (signing turned on, the document deleted): what was typed is not dropped as no change.
            return $etag === $document->etag ? $this->outcome->done($request, $backTo, 'Nothing changed')
                : $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::ChangedSinceRead->value, self::CHANGED_SINCE), DocumentForm::FORM, $backTo);
        }
        $save = new SeveralCallSave($etag, $count);
        $last = $document;
        $published = null;
        if ($clear) {
            $refused = $save->call(function (string $tag) use ($documentId, &$last): Refusal|string {
                $cleared = $this->api->clearDocumentSigning($documentId, $tag);

                return $cleared instanceof Refusal ? $cleared : ($last = $cleared)->etag;
            });
            if ($refused !== null) {
                return $this->refused($request, $save, $refused, 'clearDocumentSigning', $backTo);
            }
        }
        if ($version !== null) {
            $refused = $save->call(function (string $tag) use ($documentId, $version, $request, &$last, &$published): Refusal|string {
                $published = $this->api->publishDocumentVersion($documentId, $version, FormInput::text($request, IdempotencyKeys::FIELD), $tag);

                return $published instanceof Refusal ? $published : ($last = $published)->etag;
            });
            if ($refused !== null) {
                return $this->refused($request, $save, $refused, 'publishDocumentVersion', $backTo);
            }
        }
        if ($change !== null) {
            $refused = $save->call(function (string $tag) use ($documentId, $change, &$last): Refusal|string {
                $changed = $this->api->changeDocument($documentId, $change, $tag);

                return $changed instanceof Refusal ? $changed : ($last = $changed)->etag;
            });
            if ($refused !== null) {
                return $this->refused($request, $save, $refused, 'changeDocument', $backTo);
            }
        }
        if ($set !== null) {
            $refused = $save->call(function (string $tag) use ($documentId, $set, &$last): Refusal|string {
                $signed = $this->api->setDocumentSigning($documentId, $set, $tag);

                return $signed instanceof Refusal ? $signed : ($last = $signed)->etag;
            });
            if ($refused !== null) {
                return $this->refused($request, $save, $refused, 'setDocumentSigning', $backTo);
            }
        }

        return $this->outcome->done($request, $backTo, 'Document saved');
    }

    /**
     * Whether the form sends a change of a field that applies to the document and is closed to the person for
     * want of permission. Such a field is drawn disabled, so a
     * browser sends none of it; one that arrives anyway, sent by hand or from a page drawn before the person's
     * role changed, is answered as its disabled control would be, before anything is sent, so no part of what
     * was typed is left out without a word.
     *
     * @param  Document  $document  The document as it stands.
     * @param  DocumentInput  $input  What the form holds.
     */
    private function postedWithoutPermission(Request $request, Document $document, DocumentInput $input): bool
    {
        $closed = $this->screen->closedByPermission($document);

        return ($closed['publish'] && $request->exists(DocumentInput::TITLE) && $input->toVersion($document) !== null)
            || ($closed['audience'] && $request->exists(DocumentInput::AUDIENCE) && $input->toAudience($document) !== null)
            || ($closed['audience'] && $request->exists(DocumentInput::DESCRIPTION) && $input->toDescription($document) !== null)
            || ($closed['menu'] && $request->exists(DocumentInput::IN_MENU) && $input->inMenu !== $document->inMenu)
            || ($closed['clear'] && $request->exists(AgreementInput::SIGNED) && FormInput::text($request, AgreementInput::SIGNED) !== '1')
            || ($closed['set'] && $this->signingOf($request, $document, true) !== null);
    }

    /**
     * The change of the document's description, who can read it and whether it is in the menu, as
     * changeDocument takes it, each only where the page drew it open for this person, the form sent it, and it
     * differs from the document as it stands; a group posted without its field is not sent, never read as
     * cleared. The description goes with who can read it, which the same permission opens.
     *
     * @param  Document  $document  The document as it stands.
     * @param  DocumentInput  $input  What the form holds.
     * @param  array{publish: bool, audience: bool, menu: bool, set: bool, clear: bool}  $open  The fields open to the person.
     * @return ChangeDocumentRequest|ShownRefusal|null Null where none changed; `invalidArgument`, on the plan,
     *                                                 the role or the certification, for one of them chosen
     *                                                 with none named.
     */
    private function changeOf(Request $request, Document $document, DocumentInput $input, array $open): ChangeDocumentRequest|ShownRefusal|null
    {
        $audience = $open['audience'] && $request->exists(DocumentInput::AUDIENCE) ? $input->toAudience($document) : null;
        if ($audience instanceof ShownRefusal) {
            return $audience;
        }
        $inMenu = $open['menu'] && $request->exists(DocumentInput::IN_MENU) && $input->inMenu !== $document->inMenu;
        $description = $open['audience'] && $request->exists(DocumentInput::DESCRIPTION) ? $input->toDescription($document) : null;
        if ($audience === null && ! $inMenu && $description === null) {
            return null;
        }

        return new ChangeDocumentRequest(audience: $audience === null ? Omitted::Field : $audience->audience, inMenu: $inMenu ? $input->inMenu : Omitted::Field,
            description: $description ?? Omitted::Field);
    }

    /**
     * Signing put on, or its terms changed, as setDocumentSigning takes it: only where the terms were drawn
     * open (setDocumentSigning) and sent, the tick is on (ticked, or, on an agreement, drawn disabled and so
     * not sent), and the document must not be signed yet or its terms differ.
     *
     * @param  Document  $document  The document as it stands.
     * @param  bool  $mayAsk  Whether the terms were drawn open to the person.
     * @return SetDocumentSigningRequest|ShownRefusal|null Null where nothing is to be set; `invalidArgument`, on
     *                                                     the days, for a yes without a whole number.
     */
    private function signingOf(Request $request, Document $document, bool $mayAsk): SetDocumentSigningRequest|ShownRefusal|null
    {
        $agreement = $document->signing !== null;
        $ticked = $request->exists(AgreementInput::SIGNED) ? FormInput::text($request, AgreementInput::SIGNED) === '1' : $agreement;
        $requiredFor = AgreementInput::requiredFor($request);
        if (! $mayAsk || $requiredFor === null || ! $ticked) {
            return null;
        }
        $lifetime = AgreementInput::lifetime($request);
        if ($lifetime instanceof ShownRefusal) {
            return $lifetime;
        }
        $was = $agreement ? array_map(static fn (AgreementRequiredFor|string $use): string => $use instanceof AgreementRequiredFor ? $use->value : $use, $document->signing->requiredFor) : null;
        if ($was !== null && $was === array_map(static fn (AgreementRequiredFor $use): string => $use->value, $requiredFor) && $lifetime === $document->signing->signatureLifetimeDays) {
            return null;
        }

        return new SetDocumentSigningRequest($requiredFor, $lifetime);
    }

    /**
     * Where a call is refused: back to the page, the refusal of a signing call at the tick where the server
     * names no field and it is not of a version changed since; with the line that says what was saved where
     * an earlier call saved, without the idempotency key a version took, so the page draws a new one;
     * otherwise as any refusal, with what was typed and the tag it was sent with.
     *
     * @param  SeveralCallSave  $save  The calls made so far.
     * @param  Refusal  $refused  The refusal.
     * @param  string  $operation  The operation refused.
     */
    private function refused(Request $request, SeveralCallSave $save, Refusal $refused, string $operation, string $backTo): RedirectResponse
    {
        if ($save->saved()) {
            // A version took the key it was published under: the next sending of the text is a new one, under a new key.
            $request->request->remove(IdempotencyKeys::FIELD);
        }
        $shown = $this->refusals->forPerson($refused, $operation);
        $atTick = in_array($operation, ['clearDocumentSigning', 'setDocumentSigning'], true) && $shown->fields === [] && ! RecordTags::isStale($shown->knownCode());
        if ($atTick) {
            $shown = new ShownRefusal($shown->code, $shown->message, [AgreementInput::SIGNED => $shown->message], $shown->permission);
        }

        return $save->refusedAfterSaving($request, $this->outcome, $shown, DocumentForm::FORM, $backTo)
            ?? ($atTick ? $this->outcome->refusedShown($request, $shown, DocumentForm::FORM, $backTo) : $this->outcome->refused($request, $refused, $operation, DocumentForm::FORM, $backTo));
    }
}
