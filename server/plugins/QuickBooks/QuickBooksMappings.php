<?php

declare(strict_types=1);

namespace Plugins\QuickBooks;

use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\SettingChoice;

/**
 * The plugin's mappings, as its settings hold them (docs/design.md QBO-2): each a pick from QuickBooks'
 * lists, by its id there. A mapping that is unset answers null, and the posting that needs it waits for a
 * person, naming the setting.
 */
final readonly class QuickBooksMappings
{
    /**
     * @param  PluginSettings  $settings  The settings.
     */
    public function __construct(private PluginSettings $settings) {}

    /**
     * The account money taken by hand goes into, and QuickBooks' payment method, for cash, check or transfer.
     *
     * @param  string  $method  cash, check or transfer.
     * @return array{account: ?SettingChoice, paymentMethod: ?SettingChoice}
     */
    public function deposit(string $method): array
    {
        $fields = $this->settings->choiceMap('paymentMethodAccounts')[$method] ?? [];

        return ['account' => self::choice($fields['account'] ?? null), 'paymentMethod' => self::choice($fields['paymentMethod'] ?? null)];
    }

    /**
     * The account a payment to a person is paid from, for cash, check or transfer.
     *
     * @param  string  $method  cash, check or transfer.
     */
    public function paidFrom(string $method): ?SettingChoice
    {
        return self::choice($this->settings->choiceMap('paymentAccounts')[$method]['account'] ?? null);
    }

    /**
     * The product or service a ledger account's lines post to; for a tax, the tax's own mapping.
     *
     * @param  string  $account  The plain file's account.
     * @param  ?string  $taxName  The tax's name, for a tax.
     */
    public function item(string $account, ?string $taxName): ?SettingChoice
    {
        if ($taxName !== null) {
            return self::choice($this->settings->choiceMap('taxAccounts')[$taxName]['account'] ?? null);
        }

        return self::choice($this->settings->choiceMap('lineItems')[$account]['item'] ?? null);
    }

    /**
     * One plain account setting.
     *
     * @param  string  $key  creditAccount, instructorPayAccount or reimbursementAccount.
     */
    public function account(string $key): ?SettingChoice
    {
        return $this->settings->choice($key);
    }

    /**
     * A payment company's switch and accounts (QBO-8), by the payment plugin's name.
     *
     * @param  string  $paymentPlugin  The payment plugin's name.
     * @return array{postSales: bool, clearingAccount: ?SettingChoice, bankAccount: ?SettingChoice, feeAccount: ?SettingChoice, disputesAccount: ?SettingChoice}
     */
    public function processor(string $paymentPlugin): array
    {
        $fields = $this->settings->choiceMap('processors')[$paymentPlugin] ?? [];

        return [
            'postSales' => ($fields['postSales'] ?? false) === true,
            'clearingAccount' => self::choice($fields['clearingAccount'] ?? null),
            'bankAccount' => self::choice($fields['bankAccount'] ?? null),
            'feeAccount' => self::choice($fields['feeAccount'] ?? null),
            'disputesAccount' => self::choice($fields['disputesAccount'] ?? null),
        ];
    }

    /**
     * The payment companies whose switch is on.
     *
     * @return list<string>
     */
    public function postingSales(): array
    {
        $names = [];
        foreach ($this->settings->choiceMap('processors') as $name => $fields) {
            if (($fields['postSales'] ?? false) === true) {
                $names[] = (string) $name;
            }
        }

        return $names;
    }

    /**
     * Every payment company named in the map, switch on or off.
     *
     * @return list<string>
     */
    public function processors(): array
    {
        return array_map(strval(...), array_keys($this->settings->choiceMap('processors')));
    }

    /**
     * A pick, or null for none or a yes or no.
     *
     * @param  SettingChoice|bool|null  $value  The value.
     */
    private static function choice(SettingChoice|bool|null $value): ?SettingChoice
    {
        return $value instanceof SettingChoice ? $value : null;
    }
}
