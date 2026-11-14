<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\BeginFreshProofRequest;
use App\ApiClient\BegunFreshProof;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\ProofAnswer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * What the portal's forms that change how a person signs in share (docs/design.md POR-16, SEC-59,
 * D200): the change of password and the change of sign-in address each ask their fresh proof on their own
 * page, so nothing is kept while the proof waits. The page begins the proof for its operation when it is
 * drawn, and its one post gives the proof, where the form answered one, and then makes the change. A
 * refusal goes back to the page in the server's words, with each field it names marked, and with nothing
 * that was typed put back but what the caller names, never a secret.
 */
final readonly class SecurityForms
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show, logging the developer's message.
     * @param  AdminFeedback  $feedback  Where the refusal or the sentence is kept for the next page.
     */
    public function __construct(
        private ApiClient $api,
        private RefusalsForPeople $refusals,
        private AdminFeedback $feedback,
    ) {}

    /**
     * Begin the proof a change asks, for the page that makes it. Asked again while that proof waits, the
     * server answers the same proof with a new passkey challenge.
     *
     * @param  string  $operationId  The operation the proof is for.
     * @param  string  $personId  The person, the one record the operation names.
     */
    public function begin(string $operationId, string $personId): BegunFreshProof|Refusal
    {
        return $this->api->beginFreshProof(new BeginFreshProofRequest($operationId, ['personId' => $personId]));
    }

    /**
     * Give the proof the form answered, if it answered one.
     *
     * @param  Request  $request  The form.
     * @return ?ShownRefusal Null where it was given, or where the form answered none; otherwise the
     *                       server's refusal, with each field it names as the page names it.
     */
    public function prove(Request $request): ?ShownRefusal
    {
        $answer = ProofAnswer::fromForm($request);
        if ($answer === null) {
            return null;
        }
        $given = $this->api->giveFreshProof($answer->proofId, $answer->request());

        return $given instanceof Refusal ? $answer->onThePage($this->refusals->forPerson($given, 'giveFreshProof')) : null;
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
        $this->feedback->refused($refusal, $form);
        if ($putBack !== []) {
            $request->flashOnly($putBack);
        }

        return new RedirectResponse($backTo, 303);
    }

    /**
     * On to a page that says what was done.
     *
     * @param  string  $to  The page's address.
     * @param  string  $done  What was done, for the person.
     */
    public function done(string $to, string $done): RedirectResponse
    {
        $this->feedback->done($done);

        return new RedirectResponse($to, 303);
    }
}
