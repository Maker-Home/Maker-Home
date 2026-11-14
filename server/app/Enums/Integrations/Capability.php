<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\BackupDestination;
use App\Contracts\Capabilities\ChallengeProvider;
use App\Contracts\Capabilities\ImportSource;
use App\Contracts\Capabilities\MessageTransport;
use App\Contracts\Capabilities\PaymentProvider;
use App\Contracts\Capabilities\Provider;
use App\Contracts\Capabilities\ProviderAbility;
use App\Contracts\Capabilities\StorageProvider;

/**
 * The capabilities (docs/design.md section 6.2): each a kind of thing the core needs done by an outside
 * system, defined by one contract and never by a product (INT-1). A provider's manifest names the one
 * it implements.
 *
 * A capability whose contract is not built yet has none here, and a manifest naming it is refused. Each
 * contract carries its version as its `VERSION` constant (INT-12) and names its optional abilities as an
 * enum (INT-4).
 */
enum Capability: string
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
     * The contract a provider of this capability implements; null while it is not built.
     *
     * @return ?class-string<Provider>
     */
    public function contract(): ?string
    {
        return match ($this) {
            self::PaymentProvider => PaymentProvider::class,
            self::MessageTransport => MessageTransport::class,
            self::ImportSource => ImportSource::class,
            self::ChallengeProvider => ChallengeProvider::class,
            self::BackupDestination => BackupDestination::class,
            self::StorageProvider => StorageProvider::class,
            default => null,
        };
    }

    /**
     * The version of its contract (INT-12); null while it is not built.
     */
    public function contractVersion(): ?string
    {
        return match ($this) {
            self::PaymentProvider => PaymentProvider::VERSION,
            self::MessageTransport => MessageTransport::VERSION,
            self::ImportSource => ImportSource::VERSION,
            self::ChallengeProvider => ChallengeProvider::VERSION,
            self::BackupDestination => BackupDestination::VERSION,
            self::StorageProvider => StorageProvider::VERSION,
            default => null,
        };
    }

    /**
     * The optional abilities its contract names (INT-4).
     *
     * @return list<ProviderAbility>
     */
    public function abilities(): array
    {
        return match ($this) {
            self::PaymentProvider => PaymentProviderAbility::cases(),
            self::MessageTransport => MessageTransportAbility::cases(),
            self::ImportSource => ImportSourceAbility::cases(),
            self::ChallengeProvider => ChallengeProviderAbility::cases(),
            self::BackupDestination => BackupDestinationAbility::cases(),
            self::StorageProvider => StorageProviderAbility::cases(),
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
