<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Registrations\ReadSignatureRequestRequest;
use App\Http\Resources\Registrations\SignatureRequest as SignatureRequestAnswer;
use App\Models\Registrations\SignatureRequest;
use App\Services\Registrations\SignatureRequestAnswers;
use App\Services\Registrations\SignatureRequests;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Read a signature request (docs/design.md AGR-6): where it stands, the agreement it asks, whom it is for
 * and who signs, and the class. The page a person opens by scanning the code reads it first.
 *
 * Anyone may read it with the code's secret, in the query: its id alone is answered as a request that does
 * not exist, and a wrong secret is counted against the caller's address as a refused credential. A caller
 * whose token the emailed link was exchanged for reads that one request with no secret, and any other
 * request is answered as one that does not exist, counted as nothing (SEC-32). A caller who reads the
 * class's roster reads it with no secret, and is also given how it was sent, who made it, when, and when it
 * was signed.
 */
final readonly class ReadSignatureRequest
{
    /**
     * @param  SignatureRequests  $requests  The secret's check, and the link's.
     * @param  SignatureRequestAnswers  $answers  The answer.
     * @param  PermissionAnswer  $permissions  Whether the caller reads the class's roster.
     */
    public function __construct(
        private SignatureRequests $requests,
        private SignatureRequestAnswers $answers,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Read it.
     *
     * @param  ReadSignatureRequestRequest  $request  The secret, where one is sent.
     * @param  SignatureRequest  $signatureRequestId  The request the path names.
     * @return SignatureRequestAnswer|Refusal A refusal with code `notFound` for a wrong secret, a link's
     *                                        token issued for another request, or no secret from a caller
     *                                        who does not read the roster; `overLimit` past the address's
     *                                        number of refused credentials.
     */
    public function __invoke(ReadSignatureRequestRequest $request, SignatureRequest $signatureRequestId): SignatureRequestAnswer|Refusal
    {
        $caller = Caller::of($request);
        $secret = $request->secret();
        if ($secret === null) {
            $byLink = $this->requests->provenByLink($caller, $signatureRequestId);
            if ($byLink instanceof Refusal) {
                return $byLink;
            }
            if ($byLink === null && ($caller->isNobody() || $this->permissions->forRecord($caller, Permission::EventsRosterView, $this->requests->eventOf($signatureRequestId)) !== true)) {
                return StandardRefusals::notFound();
            }
        } else {
            $proven = $this->requests->proven($signatureRequestId, $secret, AddressFacts::of($request)->callerAddress());
            if ($proven instanceof Refusal) {
                return $proven;
            }
        }

        return $this->answers->one($signatureRequestId);
    }
}
