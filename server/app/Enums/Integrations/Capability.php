<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\BackupDestinationInterface;
use App\Contracts\Capabilities\ChallengeInterface;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PluginAbility;
use App\Contracts\Capabilities\PluginInterface;
use App\Contracts\Capabilities\SearchInterface;
use App\Contracts\Capabilities\StorageInterface;

/**
 * The capabilities (docs/design.md section 6.2): each a kind of thing the core needs done by an outside
 * system, defined by one contract and never by a product (INT-1). A plugin's manifest names the one
 * it implements.
 *
 * A capability whose contract is not built yet has none here, and a manifest naming it is refused. Each
 * contract carries its version as its `VERSION` constant (INT-12) and names its optional abilities as an
 * enum (INT-4).
 */
enum Capability: string
{
    case PaymentInterface = 'paymentInterface';
    case MessageTransportInterface = 'messageTransportInterface';
    case EventPublisherInterface = 'eventPublisherInterface';
    case ImportSourceInterface = 'importSourceInterface';
    case StorageInterface = 'storageInterface';
    case ChallengeInterface = 'challengeInterface';
    case BackupDestinationInterface = 'backupDestinationInterface';
    case LearningInterface = 'learningInterface';
    case AccessControllerInterface = 'accessControllerInterface';
    case AccountingExporterInterface = 'accountingExporterInterface';
    case AgreementSignerInterface = 'agreementSignerInterface';
    case SearchInterface = 'searchInterface';

    /**
     * The contract a plugin of this capability implements; null while it is not built.
     *
     * @return ?class-string<PluginInterface>
     */
    public function contract(): ?string
    {
        return match ($this) {
            self::PaymentInterface => PaymentInterface::class,
            self::MessageTransportInterface => MessageTransportInterface::class,
            self::ImportSourceInterface => ImportSourceInterface::class,
            self::ChallengeInterface => ChallengeInterface::class,
            self::BackupDestinationInterface => BackupDestinationInterface::class,
            self::StorageInterface => StorageInterface::class,
            self::SearchInterface => SearchInterface::class,
            default => null,
        };
    }

    /**
     * The version of its contract (INT-12); null while it is not built.
     */
    public function contractVersion(): ?string
    {
        return match ($this) {
            self::PaymentInterface => PaymentInterface::VERSION,
            self::MessageTransportInterface => MessageTransportInterface::VERSION,
            self::ImportSourceInterface => ImportSourceInterface::VERSION,
            self::ChallengeInterface => ChallengeInterface::VERSION,
            self::BackupDestinationInterface => BackupDestinationInterface::VERSION,
            self::StorageInterface => StorageInterface::VERSION,
            self::SearchInterface => SearchInterface::VERSION,
            default => null,
        };
    }

    /**
     * The optional abilities its contract names (INT-4).
     *
     * @return list<PluginAbility>
     */
    public function abilities(): array
    {
        return match ($this) {
            self::PaymentInterface => PaymentAbility::cases(),
            self::MessageTransportInterface => MessageTransportAbility::cases(),
            self::ImportSourceInterface => ImportSourceAbility::cases(),
            self::ChallengeInterface => ChallengeAbility::cases(),
            self::BackupDestinationInterface => BackupDestinationAbility::cases(),
            self::StorageInterface => StorageAbility::cases(),
            self::SearchInterface => SearchAbility::cases(),
            default => [],
        };
    }

    /**
     * How the API names it.
     */
    public function listed(): ListedCapability
    {
        return ListedCapability::from($this->value);
    }
}
