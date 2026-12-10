<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\AccountingExporterInterface;
use Tests\Support\Integrations\Conformance\AccountingExporterInterfaceConformance;
use Tests\Support\Integrations\FakeAccountingExporterPlugin;
use Tests\Support\Integrations\FakeBooks;

/**
 * The fake accounting plugin passes its contract's conformance suite (docs/design.md INT-5, PAY-15).
 */
final class FakeAccountingExporterPluginTest extends AccountingExporterInterfaceConformance
{
    /**
     * A fresh fake, with empty books.
     */
    #[\Override]
    protected function exporter(): AccountingExporterInterface
    {
        return new FakeAccountingExporterPlugin(new FakeBooks);
    }
}
