<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * The names of hooks as the API carries them (docs/design.md section 6.3, API-10): the catalogue
 * `x-catalogues.hooks`. A hook is announced by its name and never by a string.
 */
enum HookName: string
{
    case PersonCreated = 'person.created';
    case PersonUpdated = 'person.updated';
    case PersonMerged = 'person.merged';
    case MembershipStarted = 'membership.started';
    case MembershipRenewed = 'membership.renewed';
    case MembershipPlanChanged = 'membership.planChanged';
    case MembershipGraceStarted = 'membership.graceStarted';
    case MembershipLapsed = 'membership.lapsed';
    case MembershipPaused = 'membership.paused';
    case MembershipResumed = 'membership.resumed';
    case MembershipCanceled = 'membership.canceled';
    case MembershipEnded = 'membership.ended';
    case MembershipSuspended = 'membership.suspended';
    case MembershipReinstated = 'membership.reinstated';
    case IntegrationQuiet = 'integration.quiet';
    case IntegrationHeard = 'integration.heard';
    case ProviderChanged = 'provider.changed';
    case MessageBounced = 'message.bounced';
    case MessageComplained = 'message.complained';
    case SignInNewDevice = 'signIn.newDevice';
    case PasswordChanged = 'password.changed';
    case SignInAddressChanged = 'signInAddress.changed';
    case SecondFactorSetUp = 'secondFactor.setUp';
    case SecondFactorRemoved = 'secondFactor.removed';
    case SecondFactorReset = 'secondFactor.reset';
    case RoleGranted = 'role.granted';
    case RoleEnded = 'role.ended';
    case IntegrationKeyCreated = 'integrationKey.created';
    case IntegrationKeyRevoked = 'integrationKey.revoked';
    case IntegrationKeyReplaced = 'integrationKey.replaced';
    case WebhookSubscriptionChanged = 'webhookSubscription.changed';

    // The agreements part.

    /** A person signed a version of an agreement, for themselves or a child (AGR-2). */
    case AgreementSigned = 'agreement.signed';

    /** A new version of an agreement was published (AGR-1). */
    case AgreementVersionPublished = 'agreement.versionPublished';

    // The services part.

    /** A person began to hold an extra service (SVC-2). */
    case ServiceStarted = 'service.started';

    /** A holding of an extra service was paid for another term (SVC-3). */
    case ServiceRenewed = 'service.renewed';

    /** A holding of an extra service will expire soon (SVC-6). */
    case ServiceExpiring = 'service.expiring';

    /** A holding of an extra service expired (SVC-4). */
    case ServiceExpired = 'service.expired';

    /** A holding of an extra service ended and its unit is free (SVC-8). */
    case ServiceEnded = 'service.ended';

    // The payments part.

    /** A payment was taken (PAY-5). */
    case PaymentSucceeded = 'payment.succeeded';

    /** A charge failed, with its reason (PAY-21). */
    case PaymentFailed = 'payment.failed';

    /** Money of a payment went back to its payer (PAY-10). */
    case PaymentRefunded = 'payment.refunded';

    /** A payer disputed a payment with their bank (PAY-11). */
    case PaymentDisputed = 'payment.disputed';

    /** A saved method will run out before its next renewal (PAY-20). */
    case PaymentMethodExpiring = 'paymentMethod.expiring';

    // The recovery part.

    /** A case of a failed payment was opened (PAY-22). */
    case RecoveryCaseOpened = 'recoveryCase.opened';

    /** A case of a failed payment reached the day a person should get in touch (PAY-23). */
    case RecoveryCaseNeedsContact = 'recoveryCase.needsContact';

    /** A case of a failed payment was recovered or closed (PAY-22). */
    case RecoveryCaseClosed = 'recoveryCase.closed';

    // The mailing lists part.

    /** An address was subscribed to a mailing list (MSG-5). */
    case MailingListSubscribed = 'mailingList.subscribed';

    /** An address was unsubscribed from a mailing list (MSG-5). */
    case MailingListUnsubscribed = 'mailingList.unsubscribed';

    /**
     * What the hook is about, as the catalogue groups hooks.
     */
    public function area(): HookArea
    {
        return match ($this) {
            self::PersonCreated,
            self::PersonUpdated,
            self::PersonMerged => HookArea::People,
            self::MembershipStarted,
            self::MembershipRenewed,
            self::MembershipPlanChanged,
            self::MembershipGraceStarted,
            self::MembershipLapsed,
            self::MembershipPaused,
            self::MembershipResumed,
            self::MembershipCanceled,
            self::MembershipEnded,
            self::MembershipSuspended,
            self::MembershipReinstated => HookArea::Membership,
            self::IntegrationQuiet,
            self::IntegrationHeard,
            self::ProviderChanged,
            self::WebhookSubscriptionChanged => HookArea::Integrations,
            self::MessageBounced,
            self::MessageComplained => HookArea::Messages,
            self::SignInNewDevice,
            self::PasswordChanged,
            self::SignInAddressChanged,
            self::SecondFactorSetUp,
            self::SecondFactorRemoved,
            self::SecondFactorReset,
            self::RoleGranted,
            self::RoleEnded,
            self::IntegrationKeyCreated,
            self::IntegrationKeyRevoked,
            self::IntegrationKeyReplaced => HookArea::SignInAndSecurity,
            // The agreements part.
            self::AgreementSigned,
            self::AgreementVersionPublished => HookArea::People,
            // The services part.
            self::ServiceStarted,
            self::ServiceRenewed,
            self::ServiceExpiring,
            self::ServiceExpired,
            self::ServiceEnded => HookArea::Services,
            // The payments part.
            self::PaymentSucceeded,
            self::PaymentFailed,
            self::PaymentRefunded,
            self::PaymentDisputed,
            self::PaymentMethodExpiring => HookArea::Payments,
            // The recovery part.
            self::RecoveryCaseOpened,
            self::RecoveryCaseNeedsContact,
            self::RecoveryCaseClosed => HookArea::Payments,
            // The mailing lists part.
            self::MailingListSubscribed,
            self::MailingListUnsubscribed => HookArea::Messages,
        };
    }
}
