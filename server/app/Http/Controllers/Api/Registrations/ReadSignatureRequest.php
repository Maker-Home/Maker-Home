<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Registrations\ReadSignatureRequestRequest;
use App\Http\Resources\Registrations\SignatureRequest as SignatureRequestResource;
use App\Models\Registrations\SignatureRequest;
use App\Services\Registrations\SignatureRequestResources;
use App\Services\Registrations\SignatureRequests;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Read a signature request (docs/design.md AGR-6): where it stands, the agreement it asks, whom it is for
 * and who signs, and the session. The page a person opens by scanning the code reads it first.
 *
 * Anyone may read it with the code's secret, in the query: its id alone is answered as a request that does
 * not exist, and a wrong secret is written as a refused credential against the caller's address, and its
 * refusal counted once, as a failure of the class by the rate limit step. A caller
 * whose token the emailed link was exchanged for reads that one request with no secret, and any other
 * request is answered as one that does not exist, which is not written as a refused credential and is
 * counted once, as a failure of the class by the rate limit step (SEC-32). A caller who reads the
 * session's roster reads it with no secret, and is also given how it was sent, who made it, when, and when it
 * was signed; for a request made for a person at onboarding, so does a caller who records paper signatures
 * for that person (MEM-22). A request made for a person has no session.
 */
final readonly class ReadSignatureRequest
{
    /**
     * @param  SignatureRequests  $requests  The secret's check, and the link's.
     * @param  SignatureRequestResources  $resources  The answer.
     * @param  Authorizer  $permissions  Whether the caller reads the class's roster.
     */
    public function __construct(
        private SignatureRequests $requests,
        private SignatureRequestResources $resources,
        private Authorizer $permissions,
    ) {}

    /**
     * Read it.
     *
     * @param  ReadSignatureRequestRequest  $request  The secret, where one is sent.
     * @param  SignatureRequest  $signatureRequestId  The request the path names.
     * @return SignatureRequestResource|Refusal A refusal with code `notFound` for a wrong secret, a link's
     *                                          token issued for another request, or no secret from a caller
     *                                          who does not read the roster.
     */
    public function __invoke(ReadSignatureRequestRequest $request, SignatureRequest $signatureRequestId): SignatureRequestResource|Refusal
    {
        $caller = Caller::of($request);
        $secret = $request->secret();
        if ($secret === null) {
            $byLink = $this->requests->provenByLink($caller, $signatureRequestId);
            if ($byLink instanceof Refusal) {
                return $byLink;
            }
            if ($byLink === null && ($caller->isNobody() || ! $this->staffReads($caller, $signatureRequestId))) {
                return StandardRefusals::notFound();
            }
        } else {
            $proven = $this->requests->proven($signatureRequestId, $secret, AddressDetails::of($request)->callerAddress());
            if ($proven instanceof Refusal) {
                return $proven;
            }
        }

        return $this->resources->one($signatureRequestId);
    }

    /**
     * Whether a caller reads a request with no secret: one who reads the class's roster, for a check-in's
     * request; one who records paper signatures for the person, for a request made for a person.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  SignatureRequest  $request  The request.
     */
    private function staffReads(Caller $caller, SignatureRequest $request): bool
    {
        $session = $this->requests->sessionOf($request);
        if ($session !== null) {
            return $this->permissions->checkRecord($caller, [Permission::EventsRosterView, Permission::EventsRosterMineView], $session) === true;
        }
        $subject = $this->requests->subjectOf($request);

        return $subject !== null && $this->permissions->checkRecord($caller, Permission::MembersSignatureRequestView, $subject['person']) === true;
    }
}
