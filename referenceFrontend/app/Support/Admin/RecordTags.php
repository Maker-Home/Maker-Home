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
 * After `changedSinceRead` or `ifMatchNeeded` the form goes on carrying the tag it was sent with, never the
 * newer one: what was typed was written against the version the person opened, so every further press is
 * refused the same way, and nothing is saved over a version they have not seen, until they open the record
 * again (the link the refusal offers), which draws the form afresh with the record's tag as it now stands.
 *
 * After a press of Add or Remove that sent the form back to add or remove a row
 * ({@see AdminFeedback::sentBack()}), the tag that was sent is kept, as what was typed is.
 *
 * After a refusal that keeps the form's idempotency key ({@see IdempotencyKeys::keepsKey()}: a sending whose
 * outcome is not known, or one whose key was used already with other details) the tag that was sent is put
 * back with the key, so that pressing again repeats that sending as the first carried it. A form kept while the person confirms it is them keeps the tag with its other
 * fields. A record the person was given no tag of, as for one who may change it and not read it, is drawn
 * with the field empty, and the empty tag is sent: the server asks none of such a caller.
 *
 * A form that saves several records at once, one call each, carries one tag for each, under the record's id
 * (`etag[<id>]`, `<x-record-tag>` given `of`), and the controller sends each record's own back.
 */
final readonly class RecordTags
{
    /** The form's field that carries the tag. */
    public const string FIELD = 'etag';

    /** What a person is told where a form arrives without the field, in the server's words for `ifMatchNeeded`. */
    public const string NEEDED = 'Open it first, then save.';

    /** The refusals of a save not made from the version as it stands, after which the tag sent is kept. */
    private const array STALE = [RefusalCode::ChangedSinceRead, RefusalCode::IfMatchNeeded];

    /**
     * The tag one form of the page carries now: the record's, as this view read it, but after a sending of
     * the same form that keeps its idempotency key, or that was refused as not made from the version as it
     * stands, the tag that was sent.
     *
     * @param  Request  $request  The request for the page, with what the last sending of the form left.
     * @param  ?string  $form  The form's name on its page, as its refusal names it; null for a page's one form.
     * @param  ?string  $etag  The record's `etag` as this view read it; null where the person was given none.
     * @param  ?string  $of  The record's id, in a form that saves several records; null for a form of one.
     * @return string The tag; empty for a record given with none.
     */
    public static function forForm(Request $request, ?string $form, ?string $etag, ?string $of = null): string
    {
        $refused = $request->session()->get(AdminFeedback::REFUSAL);
        $sent = $request->old($of === null ? self::FIELD : self::FIELD.'.'.$of);
        if ($form !== null && $request->session()->get(AdminFeedback::SENT_BACK) === $form && is_string($sent) && $sent !== '') {
            return $sent;
        }
        if (is_array($refused) && ($refused['form'] ?? null) === $form && is_string($sent) && $sent !== ''
            && self::keepsTag(RefusalCode::tryFrom(is_string($refused['code'] ?? null) ? $refused['code'] : ''))) {
            return $sent;
        }

        return $etag ?? '';
    }

    /**
     * The tag a form sent, for the controller to hand to the client call that takes it.
     *
     * @param  Request  $request  The form.
     * @param  ?string  $of  The record's id, in a form that saves several records; null for a form of one.
     * @return ?string Null where the form carries no such field, a fault of the page: then nothing is sent,
     *                 and the form is refused with {@see NEEDED}. Empty for a record drawn with no tag.
     */
    public static function sent(Request $request, ?string $of = null): ?string
    {
        $field = $of === null ? self::FIELD : self::FIELD.'.'.$of;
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

    /**
     * Whether a form refused with a code goes on carrying the tag it sent: where it keeps its idempotency
     * key, and where the save was not made from the version as it stands.
     *
     * @param  ?RefusalCode  $code  The refusal's code; null for a code this client does not know.
     */
    private static function keepsTag(?RefusalCode $code): bool
    {
        return IdempotencyKeys::keepsKey($code) || self::isStale($code);
    }
}
