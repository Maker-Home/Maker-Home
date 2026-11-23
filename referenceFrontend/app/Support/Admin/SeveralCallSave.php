<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Support\Api\ShownRefusal;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The save of a record's one Edit that calls several operations of the API, one after another
 * (docs/codingStandards.md, Pages: a record's page has one Edit). The form decides which calls it makes and
 * sends only what differs from what was drawn; this keeps the rest the same for every such form:
 *
 * - The calls go in the order the form makes them: an operation that asks a reauthentication first, so
 *   nothing is saved before its dialog, then the record's change, then its files.
 * - The first call goes with the version tag the form was drawn with ({@see RecordTags::sent()}), and each
 *   call after it with the tag the call before it answered. Nothing is read again for a tag.
 * - Where a call is refused after an earlier one saved, the form is drawn again with the refusal at its field
 *   and, above it, {@see OTHERS_SAVED} ({@see refusedAfterSaving()}). Where what was typed was not all sent
 *   (the refused call was one of {@see call()}, the last among them too, or a call was still to come) and the
 *   refusal is not of a version changed since, what was typed is kept, so nothing typed is dropped unsent;
 *   the values it was drawn with and its tag are read afresh, so a second press sends only what still
 *   differs. Otherwise (a file refused after every call saved, or a version changed since) it is drawn from
 *   the record as it now stands. Where nothing was saved yet, the form answers the refusal as any refusal,
 *   with what was typed.
 */
final class SeveralCallSave
{
    /** What the form says above its fields where a later call was refused after an earlier one saved. */
    public const string OTHERS_SAVED = 'The other changes were saved.';

    /** The name under which the form's page is told that the other changes were saved. */
    private const string KEPT = 'severalCallSaveOthersSaved';

    /** Whether a call has saved. */
    private bool $saved = false;

    /** How many calls were made. */
    private int $made = 0;

    /** Whether a call of {@see call()} was refused, so what it carried was not saved. */
    private bool $callRefused = false;

    /**
     * @param  string  $etag  The version tag the form was drawn with.
     * @param  int  $calls  How many calls the form has to make through {@see call()}: those of what was typed.
     */
    public function __construct(private string $etag, private int $calls) {}

    /**
     * Make the next call, with the tag the call before it answered, or the form's for the first.
     *
     * @param  Closure(string): (Refusal|string)  $call  Given the tag to send, makes the call and answers the
     *                                                   tag of the record as its answer carries it, or the refusal.
     * @return ?Refusal The refusal; null where the call saved.
     */
    public function call(Closure $call): ?Refusal
    {
        $this->made++;
        $answer = $call($this->etag);
        if ($answer instanceof Refusal) {
            $this->callRefused = true;

            return $answer;
        }
        $this->etag = $answer;
        $this->saved = true;

        return null;
    }

    /**
     * A save the form made itself, outside {@see call()}, as a file's is: the calls after it go with the tag
     * it answered, and it counts as saved.
     *
     * @param  string  $etag  The tag of the record as its answer carries it.
     */
    public function savedOutside(string $etag): void
    {
        $this->etag = $etag;
        $this->saved = true;
    }

    /**
     * The tag the next call goes with: the last answered, or the form's where nothing was saved.
     */
    public function etag(): string
    {
        return $this->etag;
    }

    /**
     * Whether any call has saved.
     */
    public function saved(): bool
    {
        return $this->saved;
    }

    /**
     * Where a call was refused after an earlier one saved: the way back to the form, with the refusal at its
     * field and {@see OTHERS_SAVED} above it. Where a call of {@see call()} was refused or one was still to
     * come, and the refusal is not of a version changed since, what was typed is put back but the tag, so the
     * form reads the tag and the values it was drawn with afresh; otherwise it is drawn from the record as it
     * now stands.
     *
     * @param  Request  $request  The form's request, what was typed.
     * @param  AdminFeedback  $feedback  Where the refusal and the sentence are kept for the form's page.
     * @param  ShownRefusal  $refusal  The refusal as the person reads it, its fields named as the form names them.
     * @param  string  $form  The form's name on its page.
     * @param  string  $backTo  The form's page.
     * @return ?RedirectResponse Null where nothing was saved yet: the form answers the refusal as any.
     */
    public function refusedAfterSaving(Request $request, AdminFeedback $feedback, ShownRefusal $refusal, string $form, string $backTo): ?RedirectResponse
    {
        if (! $this->saved) {
            return null;
        }
        if (($this->callRefused || $this->made < $this->calls) && ! RecordTags::isStale($refusal->knownCode())) {
            $request->flashExcept(['_token', RecordTags::FIELD]);
        }
        $feedback->refused($refusal, $form);
        $feedback->keep(self::KEPT, ['saved' => '1']);

        return new RedirectResponse($backTo, 303);
    }

    /**
     * Whether the form's page is drawn after a later call was refused and the other changes were saved.
     *
     * @param  AdminFeedback  $feedback  Where it was kept.
     */
    public static function othersSaved(AdminFeedback $feedback): bool
    {
        return $feedback->kept(self::KEPT) !== null;
    }
}
