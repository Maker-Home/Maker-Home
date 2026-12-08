<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use Illuminate\Http\Request;

/**
 * The version a form was drawn from (docs/design.md API-26, D314): the `etag` of the record the form changes, as
 * the view that drew the form read it. The form carries it in the field {@see FIELD}, written by the kit
 * (`<x-modal-page>` and `<x-confirm-action>` take it as `etag`, any other form draws `<x-record-tag>`),
 * and the controller sends it back in `If-Match` as it was sent, read by {@see sent()} alone. The frontend
 * decides nothing of it: the server compares it, and refuses a save over a version changed since
 * (`changedSinceRead`), which the page draws in place in the server's words, with what was typed put back.
 *
 * A form drawn again from what was sent goes on carrying the tag it was sent with, never the newer one
 * ({@see keptFromSending()}): after any refusal of the form that put back what was typed with its tag (one the
 * frontend made itself before sending, or the server's, `changedSinceRead` and `ifMatchNeeded` among them,
 * or one that keeps the form's idempotency key), and after a press of Add or Remove that sent the form back
 * to add or remove a row ({@see AdminFeedback::sentBack()}). What was typed was written against the version
 * the person opened, so a further press made over a change someone else made meanwhile is refused
 * `changedSinceRead`, and nothing is saved over a version they have not seen, until they open the record again
 * (the link the refusal offers), which draws the form afresh with the record's tag as it now stands. The
 * values a form carries as it was drawn, so that only what was typed otherwise is sent, are put back with the
 * tag where the form draws them from what was sent. Where an earlier call of a save of several calls saved
 * before a later one was refused, nothing of the tag is put back ({@see SeveralCallSave::refusedAfterSaving()}),
 * so the form carries the record's tag, and its values, as it now stands. A form kept while the person
 * confirms it is them keeps the tag with its other fields. A record the person was given no tag of, as for one who may change it and not read it, is drawn
 * with the field empty, and the empty tag is sent: the server asks none of such a caller.
 *
 * A form that saves several records at once, one call each, carries one tag for each, under the record's id
 * (`etag[<id>]`, `<x-record-tag>` given `of`), and the controller sends each record's own back. A form that saves
 * one record of another type beside its own, as a person's form saves the note admins keep on them, carries
 * that record's tag in a field of its own, which {@see sent()} is given.
 */
final readonly class RecordTags
{
    /** The form's field that carries the tag. */
    public const string FIELD = 'etag';

    /** What a person is told where a form arrives without the field, in the server's words for `ifMatchNeeded`. */
    public const string NEEDED = 'Open it first, then save.';

    /** The refusals of a save not made from the version as it stands. */
    private const array STALE = [RefusalCode::ChangedSinceRead, RefusalCode::IfMatchNeeded];

    /**
     * The tag one form of the page carries now: the record's, as this view read it, but where the form is
     * drawn again from what was sent with its tag ({@see keptFromSending()}), the tag that was sent.
     *
     * @param  Request  $request  The request for the page, with what the last sending of the form left.
     * @param  ?string  $form  The form's name on its page, as its refusal names it; null for a page's one form.
     * @param  ?string  $etag  The record's `etag` as this view read it; null where the person was given none.
     * @param  ?string  $of  The record's id, in a form that saves several records; null for a form of one.
     * @return string The tag; empty for a record given with none.
     */
    public static function forForm(Request $request, ?string $form, ?string $etag, ?string $of = null): string
    {
        if (self::keptFromSending($request, $form, $of)) {
            $sent = $request->old($of === null ? self::FIELD : self::FIELD.'.'.$of);

            return is_string($sent) ? $sent : '';
        }

        return $etag ?? '';
    }

    /**
     * Whether the form is drawn again from what it sent, its tag among it: after a refusal of the form, or a
     * press of Add or Remove that sent it back, that put back the tag it was sent with. Its values as drawn
     * then come back from what was sent too, never from the record as this view read it.
     *
     * @param  Request  $request  The request for the page, with what the last sending of the form left.
     * @param  ?string  $form  The form's name on its page, as its refusal names it; null for a page's one form.
     * @param  ?string  $of  The record's id, in a form that saves several records; null for a form of one.
     */
    public static function keptFromSending(Request $request, ?string $form, ?string $of = null): bool
    {
        $sent = $request->old($of === null ? self::FIELD : self::FIELD.'.'.$of);
        if (! is_string($sent) || $sent === '') {
            return false;
        }
        if ($form !== null && $request->session()->get(AdminFeedback::SENT_BACK) === $form) {
            return true;
        }
        $refused = $request->session()->get(AdminFeedback::REFUSAL);

        return is_array($refused) && ($refused['form'] ?? null) === $form;
    }

    /**
     * The tag a form sent, for the controller to hand to the client call that takes it.
     *
     * @param  Request  $request  The form.
     * @param  ?string  $of  The record's id, in a form that saves several records; null for a form of one.
     * @param  string  $field  The form's field of the tag: {@see FIELD}, or the field of a second record of
     *                         another type that the form saves beside its own, which carries its tag apart.
     * @return ?string Null where the form carries no such field, a fault of the page: then nothing is sent,
     *                 and the form is refused with {@see NEEDED}. Empty for a record drawn with no tag.
     */
    public static function sent(Request $request, ?string $of = null, string $field = self::FIELD): ?string
    {
        $field = $of === null ? $field : $field.'.'.$of;
        if (! $request->exists($field)) {
            return null;
        }
        $sent = $request->input($field);

        return is_string($sent) ? $sent : ($sent === null ? '' : null);
    }

    /**
     * Whether a refusal says the save was not made from the version as it stands (`changedSinceRead`,
     * `ifMatchNeeded`).
     *
     * @param  ?RefusalCode  $code  The refusal's code; null for a code this client does not know.
     */
    public static function isStale(?RefusalCode $code): bool
    {
        return in_array($code, self::STALE, true);
    }
}
