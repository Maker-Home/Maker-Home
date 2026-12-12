<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Agreements;

use App\Contracts\RateLimits\TargetLimit;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Registrations\SignatureRequestDelivery;
use App\Http\Requests\Agreements\CreatePersonSignatureRequestRequest;
use App\Http\Resources\Registrations\SignatureRequest as SignatureRequestResource;
use App\Models\People\Person;
use App\Services\Agreements\AgreementDocuments;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Permissions\RecordPermissions;
use App\Services\Registrations\SignatureRequestEmails;
use App\Services\Registrations\SignatureRequestResources;
use App\Services\Registrations\SignatureRequests;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\Api\Caller;
use App\Support\Api\InputRecords;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\RateLimits\RateLimitTarget;
use App\Support\Refusal;

/**
 * Show a code to sign, or email the link, at onboarding: make a signature request for a person to sign one
 * agreement on their own phone, never on the admin's device (docs/design.md MEM-22, AGR-6). A code is shown
 * on the admin's screen for the person to scan, and its answer carries the code's secret, this once; a new
 * code for the same person and agreement ends the one before it. The link goes by email to the address the
 * person's messages go to, or to one the admin typed for this one message. A person under 18 signs their
 * own part and a parent or guardian theirs through the one request (AGR-8). A person with no age on record
 * is refused until their age is saved (changePerson's statedAge). A typed address is counted
 * under the one count every message to a typed address shares (SEC-14).
 *
 * An integration key given the permission makes a request as an admin does, and the request records the
 * key as who made it (API-22). Until the migration that keeps the key has run, a key is refused as
 * unavailable.
 */
final readonly class CreatePersonSignatureRequest
{
    /**
     * @param  SignatureRequests  $requests  Makes a code.
     * @param  SignatureRequestEmails  $emails  Sends the link.
     * @param  SignatureRequestResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who presses: the admin, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a request keeps the key that made it yet.
     * @param  AgreementDocuments  $repository  The agreement to sign.
     * @param  TargetLimit  $targets  Counts the address typed.
     * @param  AddressFingerprints  $fingerprints  The one form a typed address is counted by.
     */
    public function __construct(
        private SignatureRequests $requests,
        private SignatureRequestEmails $emails,
        private SignatureRequestResources $resources,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private AgreementDocuments $repository,
        private TargetLimit $targets,
        private AddressFingerprints $fingerprints,
    ) {}

    /**
     * Make it.
     *
     * @param  CreatePersonSignatureRequestRequest  $request  The agreement, how it reaches the person, and an address typed for the link.
     * @param  Person  $personId  The person the path names.
     * @return SignatureRequestResource|Refusal|RefusalResponse A refusal: `noCredential` for a caller who is
     *                                                          neither a person signed in nor a key;
     *                                                          `permissionMissing` for a maker who no longer
     *                                                          may, as the permission step answers one;
     *                                                          `unavailable` for a key while the update that
     *                                                          keeps it has not run; `invalidArgument` for an address
     *                                                          sent with a code; `unknownReference` naming
     *                                                          `documentId`; `alreadySigned` for a person
     *                                                          current in it; `ageNeeded` for a person with
     *                                                          no age on record; `emailNeeded` where the link has no
     *                                                          address to go to; `overLimit` past the count of
     *                                                          the address typed, the person's number of links
     *                                                          for the agreement in a day, or the maker's in an
     *                                                          hour; `unavailable` for the email way while it
     *                                                          is not offered.
     */
    public function __invoke(CreatePersonSignatureRequestRequest $request, Person $personId): SignatureRequestResource|Refusal|RefusalResponse
    {
        $caller = Caller::of($request);
        $by = $this->actors->signedIn($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'make signature requests', ['signature_requests.made_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $email = $request->email();
        $delivery = $request->delivery();
        if ($delivery === SignatureRequestDelivery::Code && $email !== null) {
            return StandardRefusals::invalidArgument(['email' => 'An address is sent only with the email way.'], 'A code takes no address.');
        }
        $agreement = $this->repository->named(InputRecords::of($request), 'documentId');
        if ($agreement === null) {
            return new Refusal(RefusalCode::UnknownReference, 'There is no agreement with that id.', 'documentId names no document that must be signed and is not retired.', ['documentId' => 'No agreement has this id.']);
        }
        if ($delivery === SignatureRequestDelivery::Code) {
            $made = $this->requests->makePersonCode($personId, $agreement, $by);
            if ($made instanceof Refusal && $made->code === RefusalCode::PermissionMissing && $made->permission === Permission::MembersSignatureRequestCreate) {
                // A maker who no longer may since the permission step: refused at the records, and counted as that step counts it.
                return RecordPermissions::notPermitted($request, Permission::MembersSignatureRequestCreate);
            }

            return $made instanceof Refusal ? $made : $this->resources->one($made->request, $made->secret);
        }
        $notOffered = $this->emails->notOffered();
        if ($notOffered !== null) {
            return $notOffered;
        }
        if ($email !== null) {
            // The admin class counts no target; the count of a typed address is one, whatever class names it.
            $over = $this->targets->countTarget(RateLimitClass::SignedInMember, RateLimitTarget::typedAddress($email, $this->fingerprints));
            if ($over !== null) {
                return $over;
            }
        }
        $sent = $this->emails->sendToPerson($personId, $agreement, $by, $email);
        if ($sent instanceof Refusal && $sent->code === RefusalCode::PermissionMissing && $sent->permission === Permission::MembersSignatureRequestCreate) {
            // A maker who no longer may since the permission step: refused at the records, and counted as that step counts it.
            return RecordPermissions::notPermitted($request, Permission::MembersSignatureRequestCreate);
        }

        return $sent instanceof Refusal || $sent instanceof RefusalResponse ? $sent : $this->resources->one($sent);
    }
}
