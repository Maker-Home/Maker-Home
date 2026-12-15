<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Reimbursements;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/payments/reimbursements/new`, from Billing, and `GET /portal/teaching/{sessionId}/reimbursements/new`,
 * from a class's card: Ask for a reimbursement, the one form a person asks to be paid back for something they
 * bought for the organization with (docs/design.md PAY-74, PAY-78, POR-12), a page of its own made for a phone
 * that opens in the modal: Amount, in the organization's currency, What for, Paid out or Credit, and the receipt,
 * a picture of it and up to two more, and Send request ({@see AskReimbursement}). From a class's card the form
 * names the class, read for its title, and sends it; from Billing it names none. A refusal comes back in the
 * server's words, with what was typed kept; a picture chosen is asked for again. The form carries the key its
 * page drew, so a second press asks once.
 */
final readonly class ShowAskReimbursement
{
    /** The page's title. */
    public const string TITLE = 'Ask for a reimbursement';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalResponses  $responses  The page when the class cannot be read.
     * @param  OrganizationTime  $organization  The organization's currency.
     * @param  IdempotencyKeys  $keys  The key the form carries, so a second press asks once.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  Session  $sessionStore  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PortalResponses $responses,
        private OrganizationTime $organization,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private Session $sessionStore,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  ?string  $sessionId  The class it is asked on, from a card's path; null from Billing.
     */
    public function __invoke(Request $request, ?string $sessionId = null): Response
    {
        $this->access->token();
        $session = $sessionId === null ? null : $this->pool->readSession($sessionId)->answer();
        if ($session instanceof Refusal) {
            return $this->responses->refusedPage($session, 'readSession', self::TITLE);
        }
        // Where the organization's currency cannot be read, the form says so and its Send request is drawn disabled.
        $currency = $this->organization->currency();

        return new Response($this->views->make('portal.reimbursements.ask', [
            'session' => $session,
            'title' => self::TITLE,
            'currency' => $currency instanceof ShownRefusal ? '' : $currency,
            'currencyRefused' => $currency instanceof ShownRefusal ? $currency : null,
            'faults' => FormFaults::fromSession($this->sessionStore),
            'form' => AskReimbursement::FORM,
            'action' => $session === null ? $this->urls->route('portal.payments.reimbursements.send') : $this->urls->route('portal.teaching.reimbursements.send', ['sessionId' => $session->id]),
            'back' => $session === null ? $this->urls->route('portal.payments') : $this->urls->route('portal.teaching.session', ['sessionId' => $session->id]),
            'idempotencyKey' => $this->keys->forForm($request, AskReimbursement::FORM),
        ])->render());
    }
}
