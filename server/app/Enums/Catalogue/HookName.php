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
        };
    }
}
