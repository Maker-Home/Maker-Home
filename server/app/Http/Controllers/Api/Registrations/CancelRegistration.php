<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\RecordAuthorization;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Http\Requests\Registrations\CancelRegistrationRequest;
use App\Http\Resources\Registrations\RegistrationCancellation;
use App\Models\Registrations\Registration;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Registrations\RegistrationResources;
use App\Services\Registrations\Registrations;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Cancel a registration for a session (EVT-7, PAY-10, CERT-5, API-22).
 *
 * Its seat is let go at once, what is still owed is voided, and the share of what was paid that its terms
 * give now, everything until `fullRefundUntil` and the session's share after it, or everything where the
 * session is canceled, is ordered back to the method that paid with no reauthentication (EVT-7). A person
 * cancels their own, their child's, or one they registered and paid for someone else, until the session
 * starts (`registrationClosed` after); an admin who manages events, and an integration key given the
 * permission, cancels any at any time and orders any more as a refund of its own; the link that manages one
 * registration cancels that one as its registrant would. What cannot go back to the method that paid, what
 * a credit spent paid, and a refund that fails later are held as credit the payer can spend at once; a
 * disputed payment refuses the cancel, and one whose payment is still going through is refused
 * `paymentUnderWay` and canceled once the payment company answers. A cancel of one that other registrations
 * of the person are linked to (CERT-5) is refused `cancelsLinked` naming them until sent with `cancelLinked`,
 * which cancels them together, each by its own terms, taking only those the caller could cancel directly;
 * the link's cancel is refused whenever any is linked. The answer names each registration canceled, what is
 * given back for each and what is held as credit; a registration canceled already is answered the same, and
 * nothing more is given back. A key is refused `unavailable` while the records cannot keep it.
 */
final readonly class CancelRegistration
{
    /**
     * @param  Registrations  $registrations  Cancels it.
     * @param  RegistrationResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who cancels: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the records a cancel writes can keep the key.
     * @param  RecordAuthorization  $authorization  Whether the caller cancels as its person or guardian, or as an admin.
     * @param  Authorizer  $permissions  Which registrations linked to it the caller could cancel directly.
     */
    public function __construct(
        private Registrations $registrations,
        private RegistrationResources $resources,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private RecordAuthorization $authorization,
        private Authorizer $permissions,
    ) {}

    /**
     * Cancel it.
     *
     * @param  CancelRegistrationRequest  $request  Why.
     * @param  Registration  $registrationId  The registration the path names.
     * @return RegistrationCancellation|Refusal A refusal: `unavailable` for a key the records cannot keep;
     *                                          `registrationClosed` for a person's own once the session has
     *                                          started; `cancelsLinked` for one that others are
     *                                          linked to, without `cancelLinked`, and for a cancel by the
     *                                          link of one any is linked to;
     *                                          `paymentUnderWay` while its payment, or that of one canceled
     *                                          with it, is going through; what the refunds part refuses.
     */
    public function __invoke(CancelRegistrationRequest $request, Registration $registrationId): RegistrationCancellation|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'cancel registrations', ['registrations.canceled_by_integration_key_id', 'refund_orders.ordered_by_integration_key_id', 'refunds.made_by_integration_key_id', 'refund_orders.confirmed_by_integration_key_id', 'invoice_adjustments.made_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        // A key reaches no registration as its person or guardian, so it cancels as an admin.
        $through = $by->isKey() ? [] : $this->authorization->listGrantingRelationships($caller, [Permission::EventsRegistrationCancel, Permission::EventsRegistrationMineCancel], $registrationId);
        $asAdmin = $through === [];
        $reason = $request->reason() ?? match (true) {
            $asAdmin => 'Canceled by an admin.',
            $through === [Relationship::Registrar] => 'Canceled by the person who registered them.',
            default => 'Canceled at the request of the person registered.',
        };
        $byLink = in_array(TokenScope::ManageRegistrationLink, $caller->scopes, true);
        // Of the registrations linked to this one, the cancel takes only those the caller could cancel
        // directly, so whoever registered and paid this seat leaves the person's own untouched.
        $mayCancel = fn (Registration $linked): bool => $this->permissions->checkRecord($caller, [Permission::EventsRegistrationCancel, Permission::EventsRegistrationMineCancel], $linked) === true;
        $canceled = $this->registrations->cancel($registrationId, $by, $asAdmin, $reason, $request->cancelLinked(), $byLink, $mayCancel);

        return $canceled instanceof Refusal ? $canceled : $this->resources->canceled($canceled, $byLink);
    }
}
