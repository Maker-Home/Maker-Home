<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\BeginReauthenticationRequest;
use App\ApiClient\BegunReauthentication;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\Reauthentications;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\ReauthenticationAnswer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Store;

/**
 * What the portal's forms that change how a person signs in share (docs/design.md POR-16, SEC-59,
 * D200): the change of password and the change of sign-in address each ask their reauthentication on their own
 * page, so nothing is kept while the reauthentication waits. The page begins the reauthentication for its operation when it is
 * drawn, and its one post gives the reauthentication, where the form answered one, and then makes the change. A
 * refusal goes back to the page in the server's words, with each field it names marked, and with nothing
 * that was typed put back but what the caller names, never a secret.
 *
 * A reauthentication given here gives the browser's session a new id, destroying the entry under the old one, as the
 * dialog's does ({@see Reauthentications::newSessionId()}). Where the reauthentication was given and the change is then
 * refused, as for a new password too short, the reauthentication still counts for the change for a few minutes, so
 * the page drawn next asks none again: it says so, and its post sends the change alone ({@see reauthenticated()}).
 */
final readonly class SecurityForms
{
    /** The name under which a press keeps, for the page it leads to, what the person does next. */
    public const string NEXT = 'signInNext';

    /** The flashed key that names the operation whose reauthentication was given on the post before. */
    public const string GIVEN_KEY = 'portal.securityReauthenticationGiven';

    /**
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show, logging the developer's message.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  Request  $request  The form being answered.
     * @param  Store  $session  The browser's session, given a new id at a reauthentication.
     */
    public function __construct(
        private ApiClient $api,
        private RefusalsForPeople $refusals,
        private FormOutcome $outcome,
        private Request $request,
        private Store $session,
    ) {}

    /**
     * Begin the reauthentication a change asks, for the page that makes it. Asked again while that reauthentication waits, the
     * server answers the same reauthentication with a new passkey challenge.
     *
     * @param  string  $operationId  The operation the reauthentication is for.
     * @param  string  $personId  The person, the one record the operation names.
     */
    public function begin(string $operationId, string $personId): BegunReauthentication|Refusal
    {
        return $this->api->beginReauthentication(new BeginReauthenticationRequest($operationId, ['personId' => $personId]));
    }

    /**
     * Give the reauthentication the form answered, if it answered one. Given, the browser's session has a new id at
     * once, and the page drawn next is told the reauthentication for the operation was given.
     *
     * @param  Request  $request  The form.
     * @param  string  $operationId  The operation the reauthentication is for.
     * @return ?ShownRefusal Null where it was given, or where the form answered none; otherwise the
     *                       server's refusal, with each field it names as the page names it.
     */
    public function prove(Request $request, string $operationId): ?ShownRefusal
    {
        $answer = ReauthenticationAnswer::fromForm($request);
        if ($answer === null) {
            return null;
        }
        $given = $this->api->answerReauthentication($answer->reauthenticationId, $answer->request());
        if ($given instanceof Refusal) {
            return $answer->onThePage($this->refusals->forPerson($given, 'answerReauthentication'));
        }
        $this->session->flash(self::GIVEN_KEY, $operationId);
        Reauthentications::newSessionId($this->session);

        return null;
    }

    /**
     * Whether the post before gave the reauthentication for an operation, whose change was then refused: the reauthentication
     * still counts, so the page asks none again.
     *
     * @param  string  $operationId  The operation.
     */
    public function reauthenticated(string $operationId): bool
    {
        return $this->session->get(self::GIVEN_KEY) === $operationId;
    }

    /**
     * The refusal as a page may show it.
     *
     * @param  Refusal  $refusal  The API's refusal.
     * @param  string  $operationId  The operation that refused, for the log.
     */
    public function shown(Refusal $refusal, string $operationId): ShownRefusal
    {
        return $this->refusals->forPerson($refusal, $operationId);
    }

    /**
     * Back to the form's page with the refusal beside it. Every answer is a 303, so a reload never sends
     * the form twice.
     *
     * @param  Request  $request  The form's request.
     * @param  ShownRefusal  $refusal  The refusal.
     * @param  string  $form  The form's name on its page.
     * @param  string  $backTo  The page's address.
     * @param  list<string>  $putBack  The fields whose value as typed the form shows again; never a secret.
     */
    public function back(Request $request, ShownRefusal $refusal, string $form, string $backTo, array $putBack = []): RedirectResponse
    {
        return $this->outcome->refusedShown($request, $refusal, $form, $backTo, $putBack === [] ? [] : $request->only($putBack));
    }

    /**
     * On to a page whose notice says what was done, in one line, and which says under its head what the
     * person does next (<x-kept-line> of {@see NEXT}).
     *
     * @param  string  $to  The page's address.
     * @param  string  $done  What was done, as "Link sent".
     * @param  string  $next  What the person does next, or what else came of it, for the page.
     */
    public function done(string $to, string $done, string $next): RedirectResponse
    {
        $this->outcome->keep(self::NEXT, ['words' => $next]);

        return $this->outcome->done($this->request, $to, $done);
    }
}
