<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Enums\Integrations\Capability;
use App\Enums\Integrations\ChoiceMapEntries;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Pricing\Tax;
use App\Services\Ledger\LedgerPeriods;
use App\Services\Reports\Money\MoneyReportWords;

/**
 * The entries of the core's lists a choice map is keyed by (docs/design.md INT-17): each entry's key, which
 * the map keeps, and the name a page shows. They are read when asked, from what the system holds now.
 */
final readonly class ChoiceMapEntryLists
{
    /**
     * @param  PluginRegistry  $registry  The payment plugins that are on.
     */
    public function __construct(private PluginRegistry $registry) {}

    /**
     * The entries of a list, by key, in the order a page shows them.
     *
     * @param  ChoiceMapEntries  $list  The list.
     * @return array<string, string> Each entry's name, by its key.
     */
    public function entries(ChoiceMapEntries $list): array
    {
        return match ($list) {
            ChoiceMapEntries::PaymentMethods => ['cash' => 'Cash', 'check' => 'Check', 'transfer' => 'Transfer'],
            ChoiceMapEntries::LedgerAccounts => self::ledgerAccounts(),
            ChoiceMapEntries::Taxes => $this->taxes(),
            ChoiceMapEntries::PaymentPlugins => $this->paymentPlugins(),
        };
    }

    /**
     * The accounts of the plain file but the taxes, which are a list of their own: each type of line, Credit,
     * and the accounts of sales read in (PAY-15).
     *
     * @return array<string, string>
     */
    private static function ledgerAccounts(): array
    {
        $accounts = [];
        foreach (InvoiceLineType::cases() as $type) {
            $words = MoneyReportWords::type($type);
            $accounts[$words] = $words;
        }
        foreach ([LedgerPeriods::CREDIT_WORDS, MoneyReportWords::OUTSIDE_SALES, MoneyReportWords::OUTSIDE_TAX, MoneyReportWords::OUTSIDE_INVOICE_SALES, MoneyReportWords::OUTSIDE_INVOICE_TAX] as $words) {
            $accounts[$words] = $words;
        }

        return $accounts;
    }

    /**
     * The taxes of the tax table, by name, each once.
     *
     * @return array<string, string>
     */
    private function taxes(): array
    {
        $taxes = [];
        foreach (Tax::query()->distinct()->orderBy('name')->pluck('name') as $name) {
            $taxes[(string) $name] = (string) $name;
        }

        return $taxes;
    }

    /**
     * The payment plugins that are on, by name.
     *
     * @return array<string, string>
     */
    private function paymentPlugins(): array
    {
        $plugins = [];
        foreach ($this->registry->ofCapability(Capability::PaymentInterface) as $plugin) {
            $plugins[$plugin->name()] = $plugin->name();
        }

        return $plugins;
    }
}
