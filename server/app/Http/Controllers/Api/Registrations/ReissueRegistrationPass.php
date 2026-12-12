<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\RateLimits\TargetLimit;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Resources\Registrations\Registration;
use App\Jobs\Registrations\SendNewClassPass;
use App\Models\Registrations\Registration as RegistrationRecord;
use App\Services\Registrations\ClassPasses;
use App\Services\Registrations\ClassPassNotices;
use App\Services\Registrations\RegistrationResources;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\PublicIdGenerator;
use App\Support\RateLimits\RateLimitTarget;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Send a new class pass for a registration (docs/design.md EVT-33, R57, SEC-36): "Send a new pass" on My
 * registrations, for the person registered or their guardian signed in, and on the class's registrations
 * for an admin who manages events, when the pass was lost. The server keeps a pass only as a fingerprint,
 * so it never shows one again: it issues a new pass and sends it to the address the confirmation went to,
 * and the passes issued before stop working as it is issued. The new pass is issued and sent by a job in
 * the worker, so the answer is the registration as it stands when that is ordered. Each call is counted
 * against the limit of mail to that address (R278), and a repeat with the same idempotency key sends
 * nothing more.
 */
final readonly class ReissueRegistrationPass
{
    /**
     * @param  ClassPasses  $passes  Whether it holds a pass that works.
     * @param  ClassPassNotices  $notices  Who the new pass goes to.
     * @param  TargetLimit  $targets  Counts the mail to that address.
     * @param  AddressFingerprints  $fingerprints  The one form an address is counted by.
     * @param  PublicIdGenerator  $ids  The id of this asking, which a send tried again shares.
     * @param  Dispatcher  $jobs  Pushes the job that issues and sends it.
     * @param  RegistrationResources  $resources  The answer.
     */
    public function __construct(
        private ClassPasses $passes,
        private ClassPassNotices $notices,
        private TargetLimit $targets,
        private AddressFingerprints $fingerprints,
        private PublicIdGenerator $ids,
        private Dispatcher $jobs,
        private RegistrationResources $resources,
    ) {}

    /**
     * Order the new pass.
     *
     * @param  RegistrationRecord  $eventRegistrationId  The registration the path names.
     * @return Registration|Refusal A refusal: `passNotIssued` where the registration holds no pass that
     *                              works, as a seat priced as a member's never does; `overLimit` where
     *                              the address has been sent too much mail this minute.
     */
    public function __invoke(RegistrationRecord $eventRegistrationId): Registration|Refusal
    {
        $last = $this->passes->lastWorking($eventRegistrationId);
        if ($last === null) {
            return new Refusal(RefusalCode::PassNotIssued, 'This registration has no pass to replace. A pass comes only with a seat priced for a nonmember, and a member shows their badge.', 'The registration holds no class pass that works.');
        }
        $recipient = $this->notices->recipientOf($eventRegistrationId);
        $address = $recipient === null ? null : $this->notices->addressOf($recipient);
        if ($address !== null) {
            $over = $this->targets->countTarget(RateLimitClass::SignedInMember, RateLimitTarget::typedAddress($address, $this->fingerprints));
            if ($over !== null) {
                return $over->refusal;
            }
        }
        $this->jobs->dispatch(new SendNewClassPass($eventRegistrationId->public_id, $last, $this->ids->next()->value));

        return $this->resources->registrations([$eventRegistrationId])[0];
    }
}
