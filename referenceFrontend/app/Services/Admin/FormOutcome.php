<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\NoPermission;
use App\Support\Kit\Repeater;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Where an admin form's browser goes once the API has answered (docs/design.md API-3, SEC-59): back to
 * a page, with the sentence for what was done, or with the refusal in the API's own words beside the
 * form and what was entered put back. A refusal that says a reauthentication is needed, when the form names
 * the record the reauthentication is for, or that the second factor is needed again, sends the browser back to the
 * page with the dialog that confirms it is you instead, and its one answer sends the form again
 * ({@see Reauthentications::roundTrip()}). Every answer is a 303, so a reload never sends the form twice.
 *
 * It is the one path a write is answered by (docs/codingStandards.md, Pages): a controller, or a service its
 * constructor takes, answers through it, and nothing else writes AdminFeedback. What was typed goes back with
 * a refusal as it was sent, the form's idempotency key and version tag with it, so a press sent again is the
 * same press and a change made meanwhile is still refused.
 */
final readonly class FormOutcome
{
    /** The name under which a form's page is told what a save of several calls saved before a later call was refused. */
    public const string PARTLY_DONE = 'partlyDone';

    /**
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show, logging the developer's message.
     * @param  Reauthentications  $reauthentications  The dialog that confirms it is you.
     * @param  AdminFeedback  $feedback  Where the sentence or the refusal is kept for the page.
     */
    public function __construct(
        private RefusalsForPeople $refusals,
        private Reauthentications $reauthentications,
        private AdminFeedback $feedback,
    ) {}

    /**
     * Go on to the next page of a flow, with nothing said: a step of a flow, such as the checkout page a
     * press opens, or the page of a code to scan.
     *
     * @param  string  $to  The page's address.
     */
    public function to(string $to): RedirectResponse
    {
        return new RedirectResponse($to, 303);
    }

    /**
     * The action was done: back to a page that says so.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $to  The page's address.
     * @param  string  $done  What was done, for the person.
     */
    public function done(Request $request, string $to, string $done): RedirectResponse
    {
        $this->feedback->done($done);

        return new RedirectResponse($to, 303);
    }

    /**
     * A press of Add or Remove under a list of rows, sent with script off (App\Support\Kit\Repeater):
     * nothing is saved, and the browser goes back to the form, drawn with what was typed and one row more
     * or one row less. The form's controller asks this first.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $form  The form's name on its page.
     * @param  string  $backTo  The form's own page.
     * @return ?RedirectResponse Null where the form was sent by its Save, to be sent on.
     */
    public function rowsChanged(Request $request, string $form, string $backTo): ?RedirectResponse
    {
        $pressed = $request->input(Repeater::FIELD);
        // Read nothing more of a form that pressed no list's button: its files are the save's to take.
        if (! is_string($pressed)) {
            return null;
        }
        $input = Repeater::changed($request->except(['_token', Repeater::FIELD]), $pressed);
        if ($input === null) {
            return null;
        }
        $request->replace($input);

        return $this->shownAgain($request, $form, $backTo);
    }

    /**
     * Nothing was saved, and the form is drawn again with what was typed and no refusal, beside an answer
     * kept for it ({@see keep()}), as a preview: a press of Preview, or of Add or Remove under a list of rows.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $form  The form's name on its page.
     * @param  string  $backTo  The form's page.
     * @param  ?array<string, mixed>  $typed  What is put back: null for all that was sent but the session's
     *                                        token; a list of its own where a field may not be drawn back.
     */
    public function shownAgain(Request $request, string $form, string $backTo, ?array $typed = null): RedirectResponse
    {
        $this->feedback->sentBack($form);
        if ($typed === null) {
            $request->flashExcept(['_token']);
        } elseif ($typed !== []) {
            $request->session()->flash('_old_input', $typed);
        }

        return new RedirectResponse($backTo, 303);
    }

    /**
     * The API refused the action: back to the page with the refusal beside the form, or, for a
     * reauthentication the action needs or the second factor again, back to the page with the dialog. A form sent
     * after its dialog and still refused for the same reason is shown the refusal and never asked for
     * another (SEC-59).
     *
     * @param  Request  $request  The form's request.
     * @param  Refusal  $refusal  The API's refusal.
     * @param  string  $operation  The operation that refused, for the log.
     * @param  string  $form  The form's name on its page.
     * @param  string  $backTo  The page's address.
     * @param  ?array<string, string>  $reauthenticationFor  The record a reauthentication is for, as the operation's path
     *                                                       parameters by name; null for an action that never asks for one.
     * @param  list<string>  $notKept  The fields, dotted, that are never put back, as a secret typed.
     */
    public function refused(Request $request, Refusal $refusal, string $operation, string $form, string $backTo, ?array $reauthenticationFor = null, array $notKept = []): RedirectResponse
    {
        $shown = $this->reauthentications->roundTrip($this->refusals->forPerson($refusal, $operation), $operation, $reauthenticationFor, $request, $form, $backTo);
        if ($shown instanceof RedirectResponse) {
            return $shown;
        }
        $this->feedback->refused($shown, $form);
        $request->flashExcept(['_token', ...$notKept]);

        return new RedirectResponse($backTo, 303);
    }

    /**
     * The form arrived without the version of the record it was drawn from (App\Support\Admin\RecordTags::sent()
     * null), a fault of the page: nothing was sent, and it goes back to the page as the API's `ifMatchNeeded`
     * would, in its words, with what was entered put back, and the fault logged.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $operation  The operation the form would have called, for the log.
     * @param  string  $form  The form's name on its page.
     * @param  string  $backTo  The page's address.
     */
    public function untagged(Request $request, string $operation, string $form, string $backTo): RedirectResponse
    {
        $this->feedback->refused($this->refusals->untagged($operation), $form);
        $request->flashExcept(['_token']);

        return new RedirectResponse($backTo, 303);
    }

    /**
     * A refusal the frontend makes itself, before or without a call, or one already made fit to show (a
     * service's round trip through the dialog that confirms it is you is done): back to the page with it
     * beside the form, or as the page's notice where it names none, and what was typed put back.
     *
     * @param  Request  $request  The form's request.
     * @param  ShownRefusal  $refusal  The refusal as the person reads it.
     * @param  ?string  $form  The form's name on its page; null for a refusal that names no form.
     * @param  string  $backTo  The page's address.
     * @param  ?array<string, mixed>  $typed  What is put back in the form: null for all that was sent but
     *                                        the session's token; a list of its own where a field may not be
     *                                        drawn back (a secret), empty for nothing.
     * @param  list<string>  $notKept  Where all that was sent is put back, the fields, dotted, that are not, as a secret typed.
     */
    public function refusedShown(Request $request, ShownRefusal $refusal, ?string $form, string $backTo, ?array $typed = null, array $notKept = []): RedirectResponse
    {
        $this->feedback->refused($refusal, $form);
        if ($typed === null) {
            $request->flashExcept(['_token', ...$notKept]);
        } elseif ($typed !== []) {
            $request->session()->flash('_old_input', $typed);
        }

        return new RedirectResponse($backTo, 303);
    }

    /**
     * A press the person may not make, posted anyway, as a control drawn disabled would not send it: nothing
     * is sent to the API, and the press goes back to its page with the refusal beside its form, in the words
     * the disabled control says, and nothing typed is put back. The API still refuses what the person may
     * not do; this answers the press before any call is made, as the page that drew it disabled would. It is
     * given only a press the person is known not to be allowed (App\Services\Admin\CurrentPerson::knownNotPermitted()),
     * asked by the operation's own permission, and the page draws the refusal where the press's box is not.
     *
     * @param  Request  $request  The press.
     * @param  string  $form  The form's name on its page.
     * @param  string  $backTo  The page's address.
     */
    public function notPermitted(Request $request, string $form, string $backTo): RedirectResponse
    {
        return $this->refusedShown($request, new ShownRefusal(RefusalCode::PermissionMissing->value, NoPermission::WORDS), $form, $backTo, []);
    }

    /**
     * A save of several calls where a later call was refused after an earlier one went through
     * (docs/codingStandards.md, Pages: a save of several calls says what it left unsent): back to the form
     * with the refusal at its field and, above it, what was saved, kept under {@see PARTLY_DONE}.
     *
     * @param  Request  $request  The form's request.
     * @param  ShownRefusal  $refusal  The refusal as the person reads it, its fields named as the form names them.
     * @param  string  $form  The form's name on its page.
     * @param  string  $backTo  The form's page.
     * @param  string  $saved  What the form says above its fields: that the other changes were saved, or that
     *                         some were and the rest are to be sent again.
     * @param  bool  $keepTyped  Whether what was typed is put back but the version tag, so the form reads its
     *                           tag afresh and nothing typed is dropped unsent; otherwise it is drawn from the
     *                           record as it now stands.
     * @param  list<string>  $notKept  The fields, dotted, that are never put back, as a secret typed.
     */
    public function partlyDone(Request $request, ShownRefusal $refusal, string $form, string $backTo, string $saved, bool $keepTyped, array $notKept = []): RedirectResponse
    {
        if ($keepTyped) {
            $request->flashExcept(['_token', RecordTags::FIELD, ...$notKept]);
        }
        $this->feedback->refused($refusal, $form);
        $this->feedback->keep(self::PARTLY_DONE, ['saved' => $saved]);

        return new RedirectResponse($backTo, 303);
    }

    /**
     * A press that changed nothing, such as a preview: on to the page, which shows the answer kept for it
     * ({@see keep()}), with no sentence and the form as it was drawn.
     *
     * @param  string  $to  The page's address.
     */
    public function showKept(string $to): RedirectResponse
    {
        return new RedirectResponse($to, 303);
    }

    /**
     * Keep an answer the API gave for the page the write goes back to, beside the sentence or the refusal,
     * such as a preview or what the server did with an account. Never a secret.
     *
     * @param  string  $name  What it is, as the next page asks for it.
     * @param  array<array-key, mixed>  $values  The answer's fields, or its records.
     */
    public function keep(string $name, array $values): void
    {
        $this->feedback->keep($name, $values);
    }

    /**
     * Where a refusal is already kept for the form's page, have it also stand beside one more field, as a
     * file chosen that was not sent is asked for again beside its own field. A field the refusal already
     * names keeps its words.
     *
     * @param  string  $form  The form's name on its page.
     * @param  string  $field  The field.
     * @param  string  $words  What is said beside it.
     */
    public function alsoAtField(string $form, string $field, string $words): void
    {
        $kept = $this->feedback->refusal();
        if ($kept === null || isset($kept->fields[$field])) {
            return;
        }
        $this->feedback->refused(new ShownRefusal($kept->code, $kept->message, [...$kept->fields, $field => $words], $kept->permission), $form);
    }
}
