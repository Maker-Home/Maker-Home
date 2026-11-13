<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * The capabilities as the API names them (the contract's `capability`). It is the designed contract's
 * list, which does not yet hold `backupDestination`: a provider of a capability missing here is not
 * listed by the API until the contract names it. Every case is a {@see Capability} of the same value.
 */
enum ListedCapability: string
{
    case PaymentProvider = 'paymentProvider';
    case MessageTransport = 'messageTransport';
    case EventPublisher = 'eventPublisher';
    case ImportSource = 'importSource';
    case StorageProvider = 'storageProvider';
    case ChallengeProvider = 'challengeProvider';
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
