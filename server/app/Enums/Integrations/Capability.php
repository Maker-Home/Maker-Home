<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\AccountingExporterInterface;
use App\Contracts\Capabilities\BackupDestinationInterface;
use App\Contracts\Capabilities\ChallengeInterface;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PluginAbility;
use App\Contracts\Capabilities\PluginInterface;
use App\Contracts\Capabilities\SessionPublisherInterface;
use App\Contracts\Capabilities\StorageInterface;

/**
 * The capabilities, each a type of thing the core needs done by an outside system, defined by one
 * contract and never by a product (INT-1, INT-2).
 *
 * A plugin's manifest names the one it implements. A capability that has no contract class here is
 * refused in a manifest. Each contract carries its version as its `VERSION` constant (INT-12) and names
 * its optional abilities as an enum (INT-4).
 */
enum Capability: string
{
    case PaymentInterface = 'paymentInterface';
    case MessageTransportInterface = 'messageTransportInterface';
    case SessionPublisherInterface = 'sessionPublisherInterface';
    case ImportSourceInterface = 'importSourceInterface';
    case StorageInterface = 'storageInterface';
    case ChallengeInterface = 'challengeInterface';
    case BackupDestinationInterface = 'backupDestinationInterface';
    case LearningInterface = 'learningInterface';
    case AccessControllerInterface = 'accessControllerInterface';
    case AccountingExporterInterface = 'accountingExporterInterface';
    case AgreementSignerInterface = 'agreementSignerInterface';

    /**
     * The contract a plugin of this capability implements; null for a capability that has no contract class.
     *
     * @return ?class-string<PluginInterface>
     */
    public function contract(): ?string
    {
        return match ($this) {
            self::PaymentInterface => PaymentInterface::class,
            self::MessageTransportInterface => MessageTransportInterface::class,
            self::SessionPublisherInterface => SessionPublisherInterface::class,
            self::ImportSourceInterface => ImportSourceInterface::class,
            self::ChallengeInterface => ChallengeInterface::class,
            self::BackupDestinationInterface => BackupDestinationInterface::class,
            self::StorageInterface => StorageInterface::class,
            self::AccountingExporterInterface => AccountingExporterInterface::class,
            default => null,
        };
    }

    /**
     * Whether its contract only reads outside production: no call of it changes anything at the outside
     * system on a developer's machine or in a test run. An import source's reads a page and runs its own
     * test (MIG-2); its one write, of the source's roll, is made in production alone, and its guard refuses
     * it everywhere else before the plugin is asked (OPS-6, MIG-42). So a plugin of it may say its dev mode
     * is reading alone (INT-2, OPS-6). Every other capability's contract writes, sends or takes money.
     */
    public function onlyReads(): bool
    {
        return $this === self::ImportSourceInterface;
    }

    /**
     * The version of its contract (INT-12); null for a capability that has no contract class.
     */
    public function contractVersion(): ?string
    {
        return match ($this) {
            self::PaymentInterface => PaymentInterface::VERSION,
            self::MessageTransportInterface => MessageTransportInterface::VERSION,
            self::SessionPublisherInterface => SessionPublisherInterface::VERSION,
            self::ImportSourceInterface => ImportSourceInterface::VERSION,
            self::ChallengeInterface => ChallengeInterface::VERSION,
            self::BackupDestinationInterface => BackupDestinationInterface::VERSION,
            self::StorageInterface => StorageInterface::VERSION,
            self::AccountingExporterInterface => AccountingExporterInterface::VERSION,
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
            self::AccountingExporterInterface => AccountingExporterAbility::cases(),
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
