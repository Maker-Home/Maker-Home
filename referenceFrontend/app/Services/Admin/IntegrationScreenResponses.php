<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\ReauthenticationFor;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * How an admin screen answers what the API answered (docs/design.md API-3, SEC-59).
 *
 * A form's call is settled the one way: done, the browser goes back to the page with a sentence that
 * says so; refused, it goes back with the API's refusal in the API's own words and what the person typed
 * (never a secret); asked for a reauthentication or the second factor again, the browser goes back to the
 * page with the dialog that confirms it is you, whose one answer sends the form again
 * ({@see Reauthentications::roundTrip()}). A page that cannot be read is the refusal itself, with the status
 * that fits, and a page whose operation asks for a recent reauthentication is drawn so under the dialog and opened
 * again once it is given.
 */
final readonly class IntegrationScreenResponses
{
    /**
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     * @param  FormOutcome  $outcome  How a write is answered, the one path.
     * @param  Reauthentications  $reauthentications  The dialog that confirms it is you.
     * @param  AdminResponses  $answers  The one refused page.
     * @param  Request  $request  The browser's request, kept for the second factor where no reauthentication names it.
     */
    public function __construct(
        private RefusalsForPeople $refusals,
        private FormOutcome $outcome,
        private Reauthentications $reauthentications,
        private AdminResponses $answers,
        private Request $request,
    ) {}

    /**
     * Settle a form's call.
     *
     * @param  object|true  $answer  What the operation answered: its success, or a Refusal.
     * @param  string  $operationId  The operation, for the log and the reauthentication.
     * @param  string  $pageAddress  The page the form is on, where the browser goes back to.
     * @param  string  $doneSentence  What the page's notice says once the change is made, as "Webhook saved".
     * @param  ?ReauthenticationFor  $reauthentication  The record and the form, where the operation asks for a reauthentication;
     *                                                  null where it never does.
     * @param  array<string, mixed>  $typed  What the person typed, to fill the
     *                                       form again after a refusal; never a secret.
     * @param  ?string  $form  The form refused, on a page of several, so its refusal and its
     *                         idempotency key are its own ({@see IdempotencyKeys}); null for none named.
     */
    public function settle(object|true $answer, string $operationId, string $pageAddress, string $doneSentence, ?ReauthenticationFor $reauthentication = null, array $typed = [], ?string $form = null): RedirectResponse
    {
        if (! $answer instanceof Refusal) {
            return $this->outcome->done($this->request, $pageAddress, $doneSentence);
        }

        return $this->refused($answer, $operationId, $pageAddress, $reauthentication, $typed, $form);
    }

    /**
     * Settle the call of a press whose result the parts drawn again show, with nothing said
     * ({@see FormOutcome::shown()}); a refusal as {@see settle()} answers it.
     *
     * @param  object|true  $answer  What the operation answered: its success, or a Refusal.
     * @param  string  $operationId  The operation, for the log and the reauthentication.
     * @param  string  $pageAddress  The page the press was made on.
     * @param  string  $parts  The parts the press redraws, one of them holding the control pressed.
     * @param  ?ReauthenticationFor  $reauthentication  The record and the form, where the operation asks for a reauthentication;
     *                                                  null where it never does.
     * @param  array<string, mixed>  $typed  What the person typed, to fill the form again after a refusal; never a secret.
     * @param  ?string  $form  The form refused, on a page of several; null for none named.
     */
    public function settleShown(object|true $answer, string $operationId, string $pageAddress, string $parts, ?ReauthenticationFor $reauthentication = null, array $typed = [], ?string $form = null): RedirectResponse
    {
        if (! $answer instanceof Refusal) {
            return $this->outcome->shown($this->request, $pageAddress, $parts);
        }

        return $this->refused($answer, $operationId, $pageAddress, $reauthentication, $typed, $form);
    }

    /**
     * A refused call: through the dialog that confirms it is the person where the refusal asks it, or back
     * to the page with the refusal, as {@see settle()} answers one.
     *
     * @param  Refusal  $answer  The refusal.
     * @param  string  $operationId  The operation.
     * @param  string  $pageAddress  The page.
     * @param  ?ReauthenticationFor  $reauthentication  The record and the form, or null.
     * @param  array<string, mixed>  $typed  What the person typed; never a secret.
     * @param  ?string  $form  The form refused; null for none named.
     */
    public function refused(Refusal $answer, string $operationId, string $pageAddress, ?ReauthenticationFor $reauthentication, array $typed, ?string $form): RedirectResponse
    {
        $shown = $this->reauthentications->roundTrip($this->refusals->forPerson($answer, $operationId), $operationId, $reauthentication?->pathParameters, $reauthentication === null ? $this->request : $reauthentication->request);

        return $shown instanceof RedirectResponse ? $shown : $this->back($shown, $pageAddress, $typed, $form);
    }

    /**
     * The form arrived without the version of the record it was drawn from (App\Support\Admin\RecordTags::sent()
     * null), a fault of the page: nothing was sent, and the browser goes back to the form's page as the API's
     * `ifMatchNeeded` would, in its words, with what was typed, and the fault logged.
     *
     * @param  string  $operationId  The operation the form would have called, for the log.
     * @param  string  $pageAddress  The page.
     * @param  array<string, mixed>  $typed  What the person typed, never a secret.
     * @param  ?string  $form  The form, on a page of several; null for none named.
     */
    public function untagged(string $operationId, string $pageAddress, array $typed = [], ?string $form = null): RedirectResponse
    {
        return $this->back($this->refusals->untagged($operationId), $pageAddress, $typed, $form);
    }

    /**
     * Send the browser back to a form's page with a refusal.
     *
     * @param  ShownRefusal  $refusal  The refusal.
     * @param  string  $pageAddress  The page.
     * @param  array<string, mixed>  $typed  What the person typed, never a secret.
     * @param  ?string  $form  The form refused, on a page of several; null for none named.
     */
    public function back(ShownRefusal $refusal, string $pageAddress, array $typed = [], ?string $form = null): RedirectResponse
    {
        return $this->outcome->refusedShown($this->request, $refusal, $form, $pageAddress, $typed);
    }

    /**
     * Answer a page whose reading the API refused: the refusal itself, or, where the operation asks for
     * a recent reauthentication, the page drawn under the dialog that confirms it is you and opened again once it
     * is given.
     *
     * @param  Refusal  $answer  The refusal.
     * @param  string  $operationId  The operation that read the page.
     * @param  string  $title  The page's title.
     * @param  ?ReauthenticationFor  $reauthentication  The record and this page's request, where the operation asks for a reauthentication.
     */
    public function unreadable(Refusal $answer, string $operationId, string $title, ?ReauthenticationFor $reauthentication = null): Response|RedirectResponse
    {
        $shown = $this->reauthentications->roundTrip($this->refusals->forPerson($answer, $operationId), $operationId, $reauthentication?->pathParameters, $reauthentication === null ? $this->request : $reauthentication->request);
        if ($shown instanceof RedirectResponse) {
            return $shown;
        }

        return $this->answers->shownRefusedPage($shown, $title);
    }
}
