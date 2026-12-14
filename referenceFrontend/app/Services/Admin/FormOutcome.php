<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\NoPermission;
use App\Support\Kit\Pills;
use App\Support\Kit\Repeater;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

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
     * Go on to another page, with nothing said, where the page is the whole answer: a step of a flow, such
     * as the checkout page a press opens, or the page of a code to scan; the new record's page after a
     * Create; the list after a Delete. The controller says why with `#[RespondsWith]`.
     *
     * @param  string  $to  The page's address.
     */
    public function to(string $to): RedirectResponse
    {
        return new RedirectResponse($to, 303);
    }

    /**
     * The action was done and its result is in view: back to the page, with nothing said, where the part
     * that holds the control pressed is drawn again and shows the result, as a switch that now reads
     * Enabled, a mark that now reads Checked in, or a row added to or taken from a card
     * (docs/codingStandards.md, Pages: a write that succeeds is answered once, where the person is looking).
     *
     * @param  Request  $request  The press's request.
     * @param  string  $to  The page the press was made on.
     * @param  string  $parts  The parts drawn again, as the press's form names them in its `data-mh-target`,
     *                         one of them holding the control pressed and the result.
     * @param  array<string, mixed>  $typed  What is put back in the page's forms, such as who was ticked on a
     *                                       side drawn again; never a secret. Empty for nothing.
     */
    public function shown(Request $request, string $to, string $parts, array $typed = []): RedirectResponse
    {
        if ($typed !== []) {
            $request->session()->flash('_old_input', $typed);
        }

        return new RedirectResponse($to, 303);
    }

    /**
     * The action was done and the page looks as it did before, as after a Save of a form, or an act whose
     * effect is elsewhere, as a message sent or a refund recorded: back to a page whose notice says so, in
     * one short line, the thing then what happened, as "Item saved" (docs/codingStandards.md, Pages).
     *
     * @param  Request  $request  The form's request.
     * @param  string  $to  The page's address.
     * @param  string  $done  What was done, two to four words with no full stop, as "Message sent".
     */
    public function done(Request $request, string $to, string $done): RedirectResponse
    {
        $this->feedback->done($done);

        return new RedirectResponse($to, 303);
    }

    /**
     * A press of Add or Remove under a list of rows, sent with script off (App\Support\Kit\Repeater):
     * nothing is saved, and the browser goes back to the form, drawn with what was typed and one row more
     * or one row less. A press of a pill's remove mark or of a line's add control, sent with script off
     * (App\Support\Kit\Pills), saves nothing either: the remove mark draws the form again without its
     * pill, and the add control keeps what was typed and opens the line's search page, which leads back to
     * the form with the thing picked added (App\Http\Controllers\Admin\Picks\AddPick). The form's
     * controller asks this first.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $form  The form's name on its page.
     * @param  string  $backTo  The form's own page.
     * @return ?RedirectResponse Null where the form was sent by its Save, to be sent on.
     */
    public function rowsChanged(Request $request, string $form, string $backTo): ?RedirectResponse
    {
        $pill = Pills::pressed($request->input(Pills::FIELD));
        if ($pill !== null) {
            return $this->pillPressed($request, $form, $backTo, $pill);
        }
        $pressed = $request->input(Repeater::FIELD);
        // Read nothing more of a form that pressed no list's button: its files are the save's to take. A file
        // is never drawn back, so what is drawn again is what was typed alone.
        if (! is_string($pressed)) {
            return null;
        }
        $input = Repeater::changed(Arr::except($request->input(), ['_token', Repeater::FIELD]), $pressed);
        if ($input === null) {
            return null;
        }

        return $this->shownAgain($request, $form, $backTo, $input);
    }

    /**
     * A press of a line of pills with script off ({@see rowsChanged()}).
     *
     * @param  Request  $request  The form's request.
     * @param  string  $form  The form's name on its page.
     * @param  string  $backTo  The form's own page.
     * @param  array{act: 'add'|'remove', line: string, of: string, within: ?string}  $pill  What was pressed.
     */
    private function pillPressed(Request $request, string $form, string $backTo, array $pill): RedirectResponse
    {
        $input = $request->except(['_token', Pills::FIELD]);
        if ($pill['act'] === 'remove') {
            $request->replace(Pills::removed($input, $pill['line'], $pill['of']));

            return $this->shownAgain($request, $form, $backTo);
        }
        $request->session()->flash('_old_input', $input);
        $request->session()->flash(Pills::BACK, ['page' => $backTo, 'form' => $form, 'line' => $pill['line']]);
        $this->feedback->sentBack($form);

        return new RedirectResponse(Pills::SEARCHES[$pill['of']].'?'.http_build_query([Pills::FOR => $pill['line'], Pills::WITHIN => $pill['within']]), 303);
    }

    /**
     * The form a line's search page leads back to, where the page was opened with script off by that
     * line's add control ({@see pillPressed()}): its address, kept with the form's typing for one more page
     * while the person searches. Null where the page was opened otherwise, as the line's panel reads it.
     *
     * @param  Request  $request  The search page's request.
     * @param  ?string  $line  The line the page names it was opened for; null for none.
     */
    public function pillSearchBack(Request $request, ?string $line): ?string
    {
        $back = $request->session()->get(Pills::BACK);
        if ($line === null || ! is_array($back) || ! is_string($back['page'] ?? null) || ! is_string($back['form'] ?? null) || ($back['line'] ?? null) !== $line) {
            return null;
        }
        $typed = $request->session()->get('_old_input');
        $request->session()->flash('_old_input', is_array($typed) ? $typed : []);
        $request->session()->flash(Pills::BACK, $back);
        $this->feedback->sentBack($back['form']);

        return $back['page'];
    }

    /**
     * A thing picked on a line's search page with script off: back to the form the line's add control was
     * pressed on, drawn with what was typed there and the thing added to the line (Pills::added()). With
     * no such form kept, to the admin's home.
     *
     * @param  Request  $request  The pick's request.
     * @param  string  $id  The thing's id.
     * @param  string  $words  The thing's name.
     * @param  string  $type  The thing's type; '' where its set has one.
     */
    public function pillPicked(Request $request, string $id, string $words, string $type): RedirectResponse
    {
        $back = $request->session()->get(Pills::BACK);
        if (! is_array($back) || ! is_string($back['page'] ?? null) || ! is_string($back['form'] ?? null) || ! is_string($back['line'] ?? null)) {
            return new RedirectResponse('/admin', 303);
        }
        $typed = $request->session()->get('_old_input');
        $request->session()->flash('_old_input', Pills::added(is_array($typed) ? $typed : [], $back['line'], $id, $words, $type));
        $this->feedback->sentBack($back['form']);

        return new RedirectResponse($back['page'], 303);
    }

    /**
     * What was typed, kept for the page this request draws itself, as a preview drawn in its answer: a field
     * drawn from what was sent reads it as it reads a form sent back.
     *
     * @param  Request  $request  The form's request.
     */
    public function typedForThisPage(Request $request): void
    {
        $request->flashExcept(['_token']);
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
