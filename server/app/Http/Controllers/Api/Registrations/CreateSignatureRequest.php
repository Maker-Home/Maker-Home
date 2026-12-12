<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\RateLimits\TargetLimit;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Registrations\SignatureRequestDelivery;
use App\Http\Requests\Registrations\CreateSignatureRequestRequest;
use App\Http\Resources\Registrations\SignatureRequest as SignatureRequestResource;
use App\Models\Registrations\EventCheckIn;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Permissions\RecordPermissions;
use App\Services\Registrations\SignatureRequestEmails;
use App\Services\Registrations\SignatureRequestResources;
use App\Services\Registrations\SignatureRequests;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\RateLimits\RateLimitTarget;
use App\Support\Refusal;

/**
 * Show code to sign, or Email the link: make a signature request for a person who waits at a class's check-in
 * on what it asks to be signed (docs/design.md AGR-6, AGR-8, CNT-7), asking one document: the one named, one
 * of the check-in's `toSign`, or where none is named the first of them. A code is shown on the card for the person to scan with
 * their own phone, and its answer carries the code's secret, this once; a new code for the same person ends
 * the one before it. The link is sent by email to the person's address, or to one the instructor typed for
 * this one message, and for a person under 18 to each parent or guardian on record as well; the answer is
 * the last request made. A typed address is counted under the one count every message to a typed address
 * shares (SEC-14). An integration key given the permission makes one, for any class, and a check-in
 * tablet's key for the class it is pointed at (HW-11), and the request records the key as who made it
 * (API-22); it stays open while the key holds the permission at that class. Until the
 * migration that keeps the key has run, a key is refused as unavailable.
 */
final readonly class CreateSignatureRequest
{
    /**
     * @param  SignatureRequests  $requests  Makes a code.
     * @param  SignatureRequestEmails  $emails  Sends the link.
     * @param  SignatureRequestResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who presses: the caller's person, or an integration key.
     * @param  TargetLimit  $targets  Counts the address typed.
     * @param  AddressFingerprints  $fingerprints  The one form a typed address is counted by.
     * @param  KeyColumns  $keyColumns  Whether the request keeps the key yet.
     */
    public function __construct(
        private SignatureRequests $requests,
        private SignatureRequestEmails $emails,
        private SignatureRequestResources $resources,
        private ActedByCaller $actors,
        private TargetLimit $targets,
        private AddressFingerprints $fingerprints,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Make it.
     *
     * @param  CreateSignatureRequestRequest  $request  How it reaches the person, and an address typed for the link.
     * @param  EventCheckIn  $eventCheckInId  The check-in the path names, which waits to sign.
     * @return SignatureRequestResource|Refusal|RefusalResponse A refusal: `noCredential` for a caller who is neither a person signed in nor a key on record;
     *                                                          `permissionMissing` for a maker who
     *                                                          no longer may make one at the class, as the
     *                                                          permission step answers one; `notFound` for a
     *                                                          check-in gone; `invalidArgument` for an address sent with
     *                                                          a code; `notWaiting` for a person checked in,
     *                                                          or one current in everything the class asks;
     *                                                          `unknownReference` naming `documentId` for a
     *                                                          document the check-in does not wait on;
     *                                                          `eventCanceled`; `attendanceSubmitted`;
     *                                                          `registrationNotValid` for a registration
     *                                                          not confirmed;
     *                                                          `emailNeeded` where the link has no address
     *                                                          to go to; `overLimit` past the count of the
     *                                                          address typed, or the person's or the
     *                                                          class's number of links; `unavailable`
     *                                                          for the email way while it is not offered,
     *                                                          and for a key while the update that keeps
     *                                                          it has not run.
     */
    public function __invoke(CreateSignatureRequestRequest $request, EventCheckIn $eventCheckInId): SignatureRequestResource|Refusal|RefusalResponse
    {
        $by = $this->actors->signedIn(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'make signature requests', ['signature_requests.made_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $email = $request->email();
        if ($request->delivery() === SignatureRequestDelivery::Code) {
            if ($email !== null) {
                return StandardRefusals::invalidArgument(['email' => 'An address is sent only with the email way.'], 'A code takes no address.');
            }
            $made = $this->requests->makeCode($eventCheckInId, $by, $request->documentId());
            if ($made instanceof Refusal && $made->code === RefusalCode::PermissionMissing && $made->permission === Permission::EventsCheckInSignatureRequestCreate) {
                // A maker who no longer may since the permission step: refused at the records, and counted as that step counts it.
                return RecordPermissions::notPermitted($request, Permission::EventsCheckInSignatureRequestCreate);
            }

            return $made instanceof Refusal ? $made : $this->resources->one($made->request, $made->secret);
        }
        $notOffered = $this->emails->notOffered();
        if ($notOffered !== null) {
            return $notOffered;
        }
        if ($email !== null) {
            // The class of the check-in counts no target; the count of a typed address is one, whatever class names it.
            $over = $this->targets->countTarget(RateLimitClass::SignedInMember, RateLimitTarget::typedAddress($email, $this->fingerprints));
            if ($over !== null) {
                return $over;
            }
        }
        $sent = $this->emails->send($eventCheckInId, $by, $email, $request->documentId());
        if ($sent instanceof Refusal && $sent->code === RefusalCode::PermissionMissing && $sent->permission === Permission::EventsCheckInSignatureRequestCreate) {
            // A maker who no longer may since the permission step: refused at the records, and counted as that step counts it.
            return RecordPermissions::notPermitted($request, Permission::EventsCheckInSignatureRequestCreate);
        }

        return $sent instanceof Refusal || $sent instanceof RefusalResponse ? $sent : $this->resources->one($sent);
    }
}
