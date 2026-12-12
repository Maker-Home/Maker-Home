<?php

declare(strict_types=1);

namespace Plugins\QuickBooks\Tests;

use App\Contracts\Capabilities\OAuthCallback;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use Plugins\QuickBooks\QuickBooksApi;
use Plugins\QuickBooks\QuickBooksConnection;
use Plugins\QuickBooks\QuickBooksPlugin;
use Plugins\QuickBooks\QuickBooksPostings;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\Integrations\MovingClock;
use Tests\Support\MemoryLogger;

/**
 * The QuickBooks plugin as its tests make it (docs/design.md QBO-1 to QBO-10): against the recorded company,
 * with its own store, a clock a test moves, and the settings mapped to the recorded company's lists.
 */
final class QuickBooksHarness
{
    /** The company, recorded. */
    public readonly RecordedQuickBooks $quickBooks;

    /** The plugin's own store. */
    public readonly MemoryPluginStore $store;

    /** The log. */
    public readonly MemoryLogger $log;

    /** The clock. */
    public readonly MovingClock $clock;

    /**
     * A harness at a fixed moment.
     */
    public function __construct()
    {
        $this->quickBooks = new RecordedQuickBooks;
        $this->store = new MemoryPluginStore;
        $this->log = new MemoryLogger;
        $this->clock = new MovingClock(new \DateTimeImmutable('2026-11-02T15:00:00Z'));
    }

    /**
     * The settings, each mapping set to the recorded company's lists.
     *
     * @return array<string, string|bool|array<array-key, mixed>>
     */
    public static function settings(): array
    {
        $pick = static fn (string $id, string $name): array => ['id' => $id, 'name' => $name];

        return [
            'clientId' => RecordedQuickBooks::CLIENT_ID,
            'clientSecret' => RecordedQuickBooks::CLIENT_SECRET,
            'sandbox' => true,
            'paymentMethodAccounts' => ['cash' => ['account' => $pick('36', 'Undeposited Funds')], 'check' => ['account' => $pick('36', 'Undeposited Funds'), 'paymentMethod' => $pick('5', 'Check')], 'transfer' => ['account' => $pick('35', 'Checking')]],
            'paymentAccounts' => ['cash' => ['account' => $pick('35', 'Checking')], 'check' => ['account' => $pick('35', 'Checking')], 'transfer' => ['account' => $pick('35', 'Checking')]],
            'lineItems' => ['Membership' => ['item' => $pick('1', 'Dues')], 'Fee' => ['item' => $pick('2', 'Fees')], 'Credit' => ['item' => $pick('4', 'Credit')]],
            'taxAccounts' => ['State sales tax' => ['account' => $pick('3', 'Sales tax')]],
            'creditAccount' => $pick('70', 'Member Credit'),
            'instructorPayAccount' => $pick('62', 'Instructor Pay'),
            'reimbursementAccount' => $pick('64', 'Reimbursements'),
            'processors' => ['Square' => ['postSales' => true, 'clearingAccount' => $pick('37', 'Square Clearing'), 'bankAccount' => $pick('35', 'Checking'), 'feeAccount' => $pick('60', 'Bank Fees'), 'disputesAccount' => $pick('61', 'Chargebacks')]],
        ];
    }

    /**
     * The plugin, with the settings changed as given; a null leaves one out.
     *
     * @param  array<string, mixed>  $changes  What differs from {@see settings()}.
     */
    public function plugin(array $changes = []): QuickBooksPlugin
    {
        $settings = array_filter([...self::settings(), ...$changes], static fn (mixed $value): bool => $value !== null);
        $context = new PluginContext('QuickBooks', new PluginSettings($settings), $this->store);
        $api = new QuickBooksApi($this->quickBooks->http, $this->log);

        return new QuickBooksPlugin($context, new QuickBooksConnection($api), new QuickBooksPostings($api), $api, $this->clock);
    }

    /**
     * The plugin, connected to the recorded company.
     *
     * @param  array<string, mixed>  $changes  What differs from {@see settings()}.
     */
    public function connected(array $changes = []): QuickBooksPlugin
    {
        $plugin = $this->plugin($changes);
        $finished = $plugin->handleCallback(new OAuthCallback('good-code', 'https://frontend.example/admin/plugins/qb/connection', ['realmId' => RecordedQuickBooks::REALM]));
        if ($finished !== true) {
            throw new \LogicException('The recorded company refused the connection.');
        }

        return $plugin;
    }
}
