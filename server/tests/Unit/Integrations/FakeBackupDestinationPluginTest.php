<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\BackupDestinationInterface;
use App\Enums\Integrations\BackupDestinationAbility;
use Tests\Support\Integrations\Conformance\BackupDestinationInterfaceConformance;
use Tests\Support\Integrations\FakeBackupDestinationPlugin;
use Tests\Support\Integrations\StoppedClock;

/**
 * The fake backup destination passes its contract's conformance suite (docs/design.md INT-5, OPS-34).
 */
final class FakeBackupDestinationPluginTest extends BackupDestinationInterfaceConformance
{
    /**
     * A fresh fake destination.
     */
    #[\Override]
    protected function destination(): BackupDestinationInterface
    {
        return new FakeBackupDestinationPlugin(new StoppedClock(new \DateTimeImmutable('@1800000000')));
    }

    /**
     * The abilities the fake declares: all of them.
     *
     * @return list<BackupDestinationAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        return BackupDestinationAbility::cases();
    }
}
