<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\AccountingExporterInterface;
use App\Contracts\Capabilities\PluginAbility;

/**
 * The optional abilities of an {@see AccountingExporterInterface} (docs/design.md INT-4, QBO-8, QBO-9).
 */
enum AccountingExporterAbility: string implements PluginAbility
{
    /**
     * It reads the entries a payment company's own connection wrote in the books, so the core matches them
     * to the ledger where it does not post that company's sales itself (QBO-9).
     */
    case ReconcilesFeed = 'reconcilesFeed';

    /** It reads the balance the books hold in each payment company's clearing account (QBO-8). */
    case ReportsBalances = 'reportsBalances';
}
