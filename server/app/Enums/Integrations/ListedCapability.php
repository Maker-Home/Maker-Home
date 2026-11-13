<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * The capabilities as the API names them (the contract's `capability`): the designed contract's list,
 * which names every {@see Capability}, each by the same value.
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
