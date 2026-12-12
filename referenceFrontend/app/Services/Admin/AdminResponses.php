<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\CurrentToken;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\OperationPermission;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * How an admin screen answers the browser after it has called the API (docs/design.md API-3, SEC-59).
 *
 * A page whose operation was refused shows the refusal in the API's own words, in the admin layout,
 * under a status that fits it. An action that was refused goes back to its form with the refusal and
 * the fields as they were typed, so each field at fault is marked on its field; an action that needs a
 * reauthentication or the second factor again goes back to its page with the dialog that confirms it is you
 * ({@see Reauthentications::roundTrip()}). An action that was done goes on to the page it names, with a
 * sentence that says so. Each action is answered through {@see FormOutcome}, the one path. What is shown once, a secret the API made, is never handed through here: a
 * screen draws it in the answer to the action itself.
 *
 * A page of the admin's whose read the API also answers to people who hold no role, such as the
 * courses, which a person reads where they can come to them, is opened only by a person whose role gives
 * its permission ({@see unlessRoleGives()}), as the API's answer to who is calling says: anyone else is
 * shown the refused page, and a person whose role's powers do not count now is led to the second factor.
 */
final readonly class AdminResponses
{
    /**
     * @param  Factory  $views  Blade.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what a person sees.
     * @param  Reauthentications  $reauthentications  The dialog that confirms it is you.
     * @param  FormOutcome  $outcome  How an action is answered.
     * @param  CurrentPerson  $person  The permissions the person's roles give, and whether they count now.
     * @param  Request  $request  The request being answered.
     */
    public function __construct(
        private Factory $views,
        private RefusalsForPeople $refusals,
        private Reauthentications $reauthentications,
        private FormOutcome $outcome,
        private CurrentPerson $person,
        private Request $request,
    ) {}

    /**
     * A page whose operation was refused.
     *
     * @param  Refusal  $refusal  The API's refusal.
     * @param  string  $operationId  The operation that refused, for the log.
     * @param  string  $title  The page's title.
     */
    public function refusedPage(Refusal $refusal, string $operationId, string $title): Response
    {
        return $this->shownRefusedPage($this->refusals->forPerson($refusal, $operationId), $title);
    }

    /**
     * The refused page of an admin's page that only a role opens, where the API's read of it is also open
     * to people who hold no role (docs/design.md PRM-11, SEC-21): null where the person may make the call
     * the page stands on through a role whose powers count now. One who may not is refused as the API
     * refuses a missing permission; one whose roles' powers do not count now is refused as needing the
     * second factor, which draws the dialog that asks for it, so neither is shown what the API gives a
     * person with no role.
     *
     * @param  string|PermissionKey  $operation  The operation the page stands on, by its id; or, where no operation asks it, the permission the contract says the page's read also asks.
     * @param  string  $title  The page's title.
     */
    public function unlessRoleGives(string|PermissionKey $operation, string $title): ?Response
    {
        $refusal = $this->unlessRoleRefusal($operation);

        return $refusal === null ? null : $this->shownRefusedPage($refusal, $title);
    }

    /**
     * The refusal of a part of a page that only a role shows, where the API's read of it is also open to
     * people who hold no role, as {@see unlessRoleGives()} words it for a whole page: null where the person
     * may make the call through a role whose powers count now.
     *
     * @param  string|PermissionKey  $operation  The operation the part stands on, by its id; or, where no operation asks it, the permission the contract says the part's read also asks.
     */
    public function unlessRoleRefusal(string|PermissionKey $operation): ?ShownRefusal
    {
        $token = $this->person->token();
        $permission = $operation instanceof PermissionKey ? $operation->value : OperationPermission::of($operation);
        if (! $this->person->allows($operation) || ! $token instanceof CurrentToken) {
            return new ShownRefusal(RefusalCode::PermissionMissing->value, 'You do not have permission to do that.', [], $permission !== '' ? $permission : null);
        }
        if (! $token->rolePowersLive) {
            return new ShownRefusal(RefusalCode::SecondFactorNeeded->value, 'Verify with your second factor to use this role, or set one up on the security page if you have none.');
        }

        return null;
    }

    /**
     * A page drawn with a refusal already fit to show: the one refused page of the admin screens.
     *
     * @param  ShownRefusal  $refusal  The refusal, as a person may see it.
     * @param  string  $title  The page's title.
     */
    public function shownRefusedPage(ShownRefusal $refusal, string $title): Response
    {
        return new Response($this->views->make('admin.refused', ['title' => $title, 'refusal' => $refusal])->render(), self::statusOf($refusal));
    }

    /**
     * An action that was refused: back to its page with the dialog when the API asks for a reauthentication
     * or the second factor again, and otherwise back to the form with the refusal.
     *
     * @param  Refusal  $refusal  The API's refusal.
     * @param  string  $operationId  The operation that refused.
     * @param  array<string, string>  $pathParameters  Its path parameters, by name, which a reauthentication names.
     * @param  Request  $request  The form the person sent.
     * @param  string  $backTo  The page the form is on, as its controller names it.
     * @param  ?string  $form  The form's name on its page, beside which the page draws the refusal; null
     *                         for a press whose refusal is the page's notice.
     */
    public function actionRefused(Refusal $refusal, string $operationId, array $pathParameters, Request $request, string $backTo, ?string $form = null): RedirectResponse
    {
        $next = $this->reauthentications->roundTrip($this->refusals->forPerson($refusal, $operationId), $operationId, $pathParameters, $request);

        return $next instanceof RedirectResponse ? $next : $this->back($next, $request, $backTo, $form);
    }

    /**
     * The form arrived without the version of the record it was drawn from (App\Support\Admin\RecordTags::sent()
     * null), a fault of the page: nothing was sent, and it goes back to the form as the API's `ifMatchNeeded`
     * would, in its words, with the fields as they were typed, and the fault logged.
     *
     * @param  string  $operationId  The operation the form would have called, for the log.
     * @param  Request  $request  The form the person sent.
     * @param  string  $backTo  The page the form is on, as its controller names it.
     * @param  ?string  $form  The form's name on its page; null for a press whose refusal is the page's notice.
     */
    public function untagged(string $operationId, Request $request, string $backTo, ?string $form = null): RedirectResponse
    {
        return $this->back($this->refusals->untagged($operationId), $request, $backTo, $form);
    }

    /**
     * Back to the form's page, which its controller names and never the browser, with a refusal and the
     * fields as they were typed.
     *
     * @param  ShownRefusal  $refusal  What to show.
     * @param  Request  $request  The form the person sent.
     * @param  string  $backTo  The page the form is on, as its controller names it.
     * @param  ?string  $form  The form's name on its page, beside which the page draws the refusal; null
     *                         for a press whose refusal is the page's notice.
     */
    public function back(ShownRefusal $refusal, Request $request, string $backTo, ?string $form = null): RedirectResponse
    {
        $input = $request->request->all();
        unset($input['_token'], $input['_method']);

        return $this->outcome->refusedShown($request, $refusal, $form, $backTo, $input);
    }

    /**
     * On to a page once an action was done, with the line that says so ({@see FormOutcome::done()}).
     *
     * @param  string  $address  The page.
     * @param  string  $sentence  What was done, as "Item saved".
     */
    public function done(string $address, string $sentence): RedirectResponse
    {
        return $this->outcome->done($this->request, $address, $sentence);
    }

    /**
     * Back to the page once an action was done whose result the parts drawn again show, with nothing said
     * ({@see FormOutcome::shown()}).
     *
     * @param  string  $address  The page the press was made on.
     * @param  string  $parts  The parts drawn again, as the press names them, one of them holding the control pressed.
     */
    public function shown(string $address, string $parts): RedirectResponse
    {
        return $this->outcome->shown($this->request, $address, $parts);
    }

    /**
     * On to another page that is the whole answer, with nothing said, as the list after a Delete
     * ({@see FormOutcome::to()}).
     *
     * @param  string  $address  The page.
     */
    public function to(string $address): RedirectResponse
    {
        return $this->outcome->to($address);
    }

    /**
     * The status a page shown with a refusal is answered with: the one decider for every screen
     * (docs/design.md API-3). A rule's refusal, and a code a newer server sends that this frontend's
     * client does not know, are 422.
     *
     * @param  ShownRefusal  $refusal  The refusal.
     */
    public static function statusOf(ShownRefusal $refusal): int
    {
        return match ($refusal->knownCode()) {
            RefusalCode::InvalidArgument => 400,
            RefusalCode::NoCredential => 401,
            RefusalCode::PermissionMissing, RefusalCode::ScopeExcludes, RefusalCode::SecondFactorNeeded, RefusalCode::ReauthenticationNeeded, RefusalCode::AddressBlocked => 403,
            RefusalCode::NotFound => 404,
            RefusalCode::OverLimit => 429,
            RefusalCode::Unavailable => 503,
            RefusalCode::Unexpected => 502,
            default => 422,
        };
    }
}
