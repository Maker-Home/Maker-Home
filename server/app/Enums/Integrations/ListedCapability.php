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
    case PaymentProvider = 'paymentProvider';
    case MessageTransport = 'messageTransport';
    case EventPublisher = 'eventPublisher';
    case ImportSource = 'importSource';
    case StorageProvider = 'storageProvider';
    case ChallengeProvider = 'challengeProvider';
    case BackupDestination = 'backupDestination';
    case LearningProvider = 'learningProvider';
    case AccessController = 'accessController';
    case AccountingExporter = 'accountingExporter';
    case AgreementSigner = 'agreementSigner';

    /**
     * The capability it names.
     */
    public function capability(): Capability
    {
        return Capability::from($this->value);
    }
}
