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
 *   and, above it, {@see OTHERS_SAVED} where nothing else was left to send, or {@see SOME_SAVED} where a call
 *   or a file was still to come, so part of what was typed was never sent ({@see refusedAfterSaving()}), and
 *   only its first sentence where the refusal is of a version changed since.
 *   Where what was typed was not all sent (the refused call was one of {@see call()}, the last among them
 *   too, or a call was still to come) and the refusal is not of a version changed since, what was typed is
 *   kept, so nothing typed is dropped unsent;
 *   the values it was drawn with and its tag are read afresh, so a second press sends only what still
 *   differs. Otherwise (a file refused after every call saved, or a version changed since) it is drawn from
 *   the record as it now stands. Where nothing was saved yet, the form answers the refusal as any refusal,
 *   with what was typed.
 */
final class SeveralCallSave
{
    /** What the form says above its fields where a later call was refused after an earlier one saved, and nothing else was left to send. */
    public const string OTHERS_SAVED = 'The other changes were saved.';

    /** What it says there where a call or a file was still to come when the refusal stopped the save. */
    public const string SOME_SAVED = 'Some changes were saved. Save again to send the rest.';

    /**
     * What it says there where a call or a file was still to come and the refusal is of a version changed
     * since: the form is drawn from the record as it now stands, so a second press would send nothing of the
     * rest, and the refusal says to open it again.
     */
    public const string SOME_SAVED_STALE = 'Some changes were saved.';

    /** The name under which the form's page is told that the other changes were saved. */
    private const string KEPT = 'severalCallSaveOthersSaved';

    /** Whether a call has saved. */
    private bool $saved = false;

    /** How many calls were made. */
    private int $made = 0;

    /** Whether a call of {@see call()} was refused, so what it carried was not saved. */
    private bool $callRefused = false;

    /** How many of the files were sent, saved or refused. */
    private int $filesSent = 0;

    /**
     * @param  string  $etag  The version tag the form was drawn with.
     * @param  int  $calls  How many calls the form has to make through {@see call()}: those of what was typed.
     * @param  int  $files  How many files the form has to send outside them ({@see fileSaved()},
     *                      {@see fileRefusedAfterSaving()}): a file chosen, or the tick that removes one.
     */
    public function __construct(private string $etag, private int $calls, private int $files = 0) {}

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
     * A call of what was typed that the form made itself, with a tag it has from an answer of its own, as a
     * new record's first calls are made with the tag its creation answered: counted as {@see call()} counts
     * one, the calls after it going with the tag it answered.
     *
     * @param  Refusal|string  $answer  The tag of the record as its answer carries it, or the refusal.
     * @return ?Refusal The refusal; null where the call saved.
     */
    public function madeOutside(Refusal|string $answer): ?Refusal
    {
        return $this->call(static fn (string $tag): Refusal|string => $answer);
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
     * A file the form sent itself, outside {@see call()}, and saved: as {@see savedOutside()}, and counted
     * among the files.
     *
     * @param  string  $etag  The tag of the record as the file's answer carries it, or the tag it was sent
     *                        with where its answer carries none.
     */
    public function fileSaved(string $etag): void
    {
        $this->filesSent++;
        $this->savedOutside($etag);
    }

    /**
     * Where a file the form sent itself was refused: counted among the files, then as {@see refusedAfterSaving()}.
     *
     * @param  Request  $request  The form's request, what was typed.
     * @param  AdminFeedback  $feedback  Where the refusal and the sentence are kept for the form's page.
     * @param  ShownRefusal  $refusal  The refusal as the person reads it, beside the file's field.
     * @param  string  $form  The form's name on its page.
     * @param  string  $backTo  The form's page.
     * @return ?RedirectResponse Null where nothing was saved yet: the form answers the refusal as any.
     */
    public function fileRefusedAfterSaving(Request $request, AdminFeedback $feedback, ShownRefusal $refusal, string $form, string $backTo): ?RedirectResponse
    {
        $this->filesSent++;

        return $this->refusedAfterSaving($request, $feedback, $refusal, $form, $backTo);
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
     * field and above it {@see SOME_SAVED} where a call or a file was still to come ({@see SOME_SAVED_STALE}
     * where the refusal is of a version changed since), and {@see OTHERS_SAVED} where nothing else was left
     * to send. Where a call of {@see call()} was refused or one was still to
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
        $stale = RecordTags::isStale($refusal->knownCode());
        if (! $stale && ($this->callRefused || $this->made < $this->calls)) {
            $request->flashExcept(['_token', RecordTags::FIELD]);
        }
        $rest = $this->made < $this->calls || $this->filesSent < $this->files;
        $feedback->refused($refusal, $form);
        $feedback->keep(self::KEPT, ['saved' => match (true) {
            ! $rest => self::OTHERS_SAVED,
            $stale => self::SOME_SAVED_STALE,
            default => self::SOME_SAVED,
        }]);

        return new RedirectResponse($backTo, 303);
    }

    /**
     * What the form's page says above its fields where it is drawn after a later call was refused and earlier
     * ones saved: {@see OTHERS_SAVED}, {@see SOME_SAVED} or {@see SOME_SAVED_STALE}; null where it is not.
     *
     * @param  AdminFeedback  $feedback  Where it was kept.
     */
    public static function othersSaved(AdminFeedback $feedback): ?string
    {
        $saved = $feedback->kept(self::KEPT)['saved'] ?? null;

        return in_array($saved, [self::OTHERS_SAVED, self::SOME_SAVED, self::SOME_SAVED_STALE], true) ? $saved : null;
    }
}
