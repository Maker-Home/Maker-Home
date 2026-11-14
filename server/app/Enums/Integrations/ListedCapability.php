<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * A kind of provider, defined by one capability contract, as the API names it.
 *
 * It names every {@see Capability}, each by the same value, so the API's list is the code's.
 */
enum ListedCapability: string
{
    /** Hosted card entry, charges, refunds and saved payment methods. */
    case PaymentProvider = 'paymentProvider';

    /** Carries a message to a person or to a shared place, and reports bounces and complaints back. */
    case MessageTransport = 'messageTransport';

    /** Creates, updates and cancels an event listing somewhere else. */
    case EventPublisher = 'eventPublisher';

    /** Reads people, memberships, payments, events and lists from another system. */
    case ImportSource = 'importSource';

    /** Stores files: signed agreements, photos, exports. */
    case StorageProvider = 'storageProvider';

    /** Puts a challenge in front of a public form when abuse is suspected. */
    case ChallengeProvider = 'challengeProvider';

    /** Receives an encrypted backup and keeps it off the server. */
    case BackupDestination = 'backupDestination';

    /** Hears from an outside course site that a person passed, so a certification can be granted. */
    case LearningProvider = 'learningProvider';

    /** Pushes who may enter into an outside door system that makes its own decisions. */
    case AccessController = 'accessController';

    /** Sends ledger totals to an accounting package. */
    case AccountingExporter = 'accountingExporter';

    /** Collects a signature on an agreement in an outside service. */
    case AgreementSigner = 'agreementSigner';

    /**
     * The capability it names.
     */
    public function capability(): Capability
    {
        return Capability::from($this->value);
    }
}
