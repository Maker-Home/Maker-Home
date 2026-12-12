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
 * Cancel a registration for an event (docs/design.md EVT-7, PAY-10): its seat is let go at once, what is
 * still owed for it is voided, and the share of what was paid that the registration's own terms give now
 * is ordered back to the card it came from, with no reauthentication: everything until its
 * `fullRefundUntil`, which is the event's cancel deadline, or the event's start where the event moved after
 * the seat was taken, and the event's share after it. Where the event is canceled, everything is given
 * back, whoever cancels and whenever. A person cancels their own, their child's, or one they registered
 * and paid for someone else, until the event starts; an admin who manages events cancels any at any time, and gives back the same share, and
 * orders any more as a refund of its own. Where a person's own cancel gives back money that cannot go back
 * to the method that paid (a seat paid in cash or by check, a payment company that can no longer be asked
 * or gives back only the whole), the cancel still goes through, and that money is held as credit the payer
 * can spend at once; so is what a credit spent paid, and a refund ordered by the cancel that fails later
 * (EVT-7). A disputed payment still refuses the cancel. The answer says what is given back, and what is
 * held as credit. A registration canceled
 * already is answered the same way, and nothing more is given back. A registration whose payment is still
 * going through is canceled once the payment company answers. The link that manages one registration, from
 * its confirmation, cancels that one registration as its registrant would.
 *
 * A registration is linked to the registrations of the same person that rest on it, since they need the
 * certification its class gives, down the chain, and to each earlier one it rests on that nothing else of
 * theirs would still rest on (CERT-5). A cancel of one that others are linked to, by its person or by an
 * admin, is refused with them named, and nothing is canceled, until it is sent again with `cancelLinked`:
 * then they are all canceled together, each given back by its own terms to its own payment, a person's
 * cancel of each as a person's and an admin's as an admin's, and the answer names each registration
 * canceled with what was given back for each. The link that manages one registration cancels that one
 * alone: where any is linked to it, its cancel is refused with them named, `cancelLinked` or not, and the
 * person signs in to cancel them together. Only the linked registrations the caller could cancel directly
 * are taken: whoever registered and paid a seat for someone else cancels that one, and a registration its
 * person made is left exactly as it stands, neither named nor canceled. An admin and a key reach every one.
 *
 * An integration key given the permission cancels any registration as an admin does, and the
 * registration, the refund it orders and confirms and the void of what was owed each record the key as
 * who did it (API-22). Until the migrations that keep the key have run, a key is refused as unavailable.
 */
final readonly class CancelEventRegistration
{
    /**
     * @param  Registrations  $registrations  Cancels it.
     * @param  RegistrationResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who cancels: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the records a cancel writes keep the key yet.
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
     * @param  Registration  $eventRegistrationId  The registration the path names.
     * @return RegistrationCancellation|Refusal A refusal: `unavailable` for a key while the update that
     *                                          keeps it has not run; `registrationClosed` for a person's own once the
     *                                          event has started; `cancelsLinked` for one that others are
     *                                          linked to, without `cancelLinked`, and for a cancel by the
     *                                          link of one any is linked to;
     *                                          `paymentUnderWay` while its payment, or that of one canceled
     *                                          with it, is going through; what the refunds part refuses.
     */
    public function __invoke(CancelRegistrationRequest $request, Registration $eventRegistrationId): RegistrationCancellation|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'cancel registrations', ['event_registrations.canceled_by_integration_key_id', 'refund_orders.ordered_by_integration_key_id', 'refunds.made_by_integration_key_id', 'refund_orders.confirmed_by_integration_key_id', 'invoice_adjustments.made_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        // A key reaches no registration as its person or guardian, so it cancels as an admin.
        $through = $by->isKey() ? [] : $this->authorization->listGrantingRelationships($caller, [Permission::EventsEventRegistrationCancel, Permission::EventsEventRegistrationMineCancel], $eventRegistrationId);
        $asAdmin = $through === [];
        $reason = $request->reason() ?? match (true) {
            $asAdmin => 'Canceled by an admin.',
            $through === [Relationship::Registrar] => 'Canceled by the person who registered them.',
            default => 'Canceled at the request of the person registered.',
        };
        $byLink = in_array(TokenScope::ManageRegistrationLink, $caller->scopes, true);
        // Of the registrations linked to this one, the cancel takes only those the caller could cancel
        // directly, so whoever registered and paid this seat leaves the person's own untouched.
        $mayCancel = fn (Registration $linked): bool => $this->permissions->checkRecord($caller, [Permission::EventsEventRegistrationCancel, Permission::EventsEventRegistrationMineCancel], $linked) === true;
        $canceled = $this->registrations->cancel($eventRegistrationId, $by, $asAdmin, $reason, $request->cancelLinked(), $byLink, $mayCancel);

        return $canceled instanceof Refusal ? $canceled : $this->resources->canceled($canceled, $byLink);
    }
}
