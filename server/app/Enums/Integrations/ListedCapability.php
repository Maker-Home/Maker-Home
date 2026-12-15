<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * A type of plugin, defined by one capability contract, as the API names it.
 *
 * It names every {@see Capability}, each by the same value, so the API's list is the code's.
 */
enum ListedCapability: string
{
    /** Hosted card entry, charges, refunds and saved payment methods. */
    case PaymentInterface = 'paymentInterface';

    /** Carries a message to a person or to a destination, and reports bounces and complaints back. */
    case MessageTransportInterface = 'messageTransportInterface';

    /** Creates, updates and cancels a session listing somewhere else. */
    case SessionPublisherInterface = 'sessionPublisherInterface';

    /** Reads people, memberships, payments, sessions and lists from another system. */
    case ImportSourceInterface = 'importSourceInterface';

    /** Stores files: signed agreements, photos, exports. */
    case StorageInterface = 'storageInterface';

    /** Puts a challenge in front of a public form when abuse is suspected. */
    case ChallengeInterface = 'challengeInterface';

    /** Receives an encrypted backup and keeps it off the server. */
    case BackupDestinationInterface = 'backupDestinationInterface';

    /** Hears from an outside program site that a person passed, so a certification can be granted. */
    case LearningInterface = 'learningInterface';

    /** Pushes who may enter into an outside door system that makes its own decisions. */
    case AccessControllerInterface = 'accessControllerInterface';

    /** Sends ledger totals to an accounting package. */
    case AccountingExporterInterface = 'accountingExporterInterface';

    /** Collects a signature on an agreement in an outside service. */
    case AgreementSignerInterface = 'agreementSignerInterface';

    /**
     * The capability it names.
     */
    public function capability(): Capability
    {
        return Capability::from($this->value);
    }
}
