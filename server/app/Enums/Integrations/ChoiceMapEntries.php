<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Services\Integrations\ChoiceMapEntryLists;

/**
 * The lists of the core a setting of type `choiceMap` is keyed by (docs/design.md INT-17): the manifest
 * names one, and the setting holds a pick for each of its entries. The entries are the core's, read when
 * the plugin's page is drawn ({@see ChoiceMapEntryLists}); the plugin never names them.
 */
enum ChoiceMapEntries: string
{
    /** The ways money is taken by hand: cash, check and transfer. */
    case PaymentMethods = 'paymentMethods';

    /** The accounts of the ledger's plain file export, a tax's among them by its name (PAY-15). */
    case LedgerAccounts = 'ledgerAccounts';

    /** The taxes of the tax table, by their names. */
    case Taxes = 'taxes';

    /** The payment plugins that are on, by their names. */
    case PaymentPlugins = 'paymentPlugins';
}
