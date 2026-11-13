<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\BackupDestination;
use App\Enums\Integrations\BackupDestinationAbility;
use Tests\Support\Integrations\Conformance\BackupDestinationConformance;
use Tests\Support\Integrations\FakeBackupDestination;
use Tests\Support\Integrations\StoppedClock;

/**
 * The fake backup destination passes its contract's conformance suite (docs/design.md INT-5, OPS-34).
 */
final class FakeBackupDestinationTest extends BackupDestinationConformance
{
    /**
     * A fresh fake destination.
     */
    #[\Override]
    protected function destination(): BackupDestination
    {
        return new FakeBackupDestination(new StoppedClock(new \DateTimeImmutable('@1800000000')));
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
