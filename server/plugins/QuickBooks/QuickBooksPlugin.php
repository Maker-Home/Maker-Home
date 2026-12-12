<?php

declare(strict_types=1);

namespace Plugins\QuickBooks;

use App\Contracts\Capabilities\AccountingBalance;
use App\Contracts\Capabilities\AccountingExporterInterface;
use App\Contracts\Capabilities\AccountingFeedEntry;
use App\Contracts\Capabilities\AccountingPosted;
use App\Contracts\Capabilities\AccountingRecord;
use App\Contracts\Capabilities\AccountingScope;
use App\Contracts\Capabilities\AccountingVoided;
use App\Contracts\Capabilities\OAuthConnector;
use App\Contracts\Capabilities\OAuthReturn;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginFact;
use App\Contracts\Capabilities\PluginProblem;
use App\Contracts\Capabilities\PluginStatus;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SettingChoice;
use App\Contracts\Capabilities\SettingOptions;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;

/**
 * The QuickBooks Online plugin (docs/design.md section 8.12, QBO-1 to QBO-10): posts each record of money the
 * core hands it to one QuickBooks company, connected by OAuth, with its accounts picked from QuickBooks' own
 * lists. What it posts, and how nothing is posted twice, is {@see QuickBooksPostings}; the connection is
 * {@see QuickBooksConnection}; the calls are {@see QuickBooksApi}.
 *
 * It holds no rule the system runs on (P14): what is posted and when is the core's. It keeps in its own
 * store the tokens, the company's id, and for each payment company the moment its switch "Post its sales and
 * refunds" was first seen on, from which that company's sales are posted (QBO-8).
 */
final readonly class QuickBooksPlugin implements AccountingExporterInterface, OAuthConnector, PluginStatus, SettingOptions
{
    /** The prefix of the store's keys of the moments a company's switch was first seen on. */
    private const string SALES_FROM = 'postSalesFrom.';

    /** The lists its settings are picked from, each the entity and its condition. */
    private const array LISTS = [
        'depositAccounts' => ['Account', "AccountType IN ('Bank', 'Other Current Asset')"],
        'bankAccounts' => ['Account', "AccountType = 'Bank'"],
        'clearingAccounts' => ['Account', "AccountType IN ('Bank', 'Other Current Asset')"],
        'expenseAccounts' => ['Account', "AccountType IN ('Expense', 'Other Expense', 'Cost of Goods Sold')"],
        'liabilityAccounts' => ['Account', "AccountType IN ('Other Current Liability', 'Long Term Liability')"],
        'items' => ['Item', "Type IN ('Service', 'NonInventory')"],
        'paymentMethods' => ['PaymentMethod', ''],
        'vendors' => ['Vendor', ''],
        'customers' => ['Customer', ''],
    ];

    /**
     * @param  PluginContext  $context  Its settings and its store.
     * @param  QuickBooksConnection  $connection  The connection.
     * @param  QuickBooksPostings  $postings  What it posts.
     * @param  QuickBooksApi  $api  The API, for its lists.
     * @param  ClockInterface  $clock  The time.
     */
    public function __construct(
        private PluginContext $context,
        private QuickBooksConnection $connection,
        private QuickBooksPostings $postings,
        private QuickBooksApi $api,
        private ClockInterface $clock,
    ) {}

    /**
     * Its own test: read the company's information, which changes nothing.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        $company = $this->connection->company($this->context, $this->clock);
        if ($company instanceof Refusal) {
            return new SelfTestOutcome(false, $company->message);
        }
        $info = $this->api->call($company, 'GET', 'companyinfo/'.rawurlencode($company->realmId));
        if ($info instanceof QuickBooksFault) {
            return new SelfTestOutcome(false, 'QuickBooks refused to name the company: '.$info->words());
        }

        return new SelfTestOutcome(true, 'Connected to '.mb_substr((string) ($info['CompanyInfo']['CompanyName'] ?? 'the company'), 0, 100).($company->sandbox ? ', a sandbox company.' : '.'));
    }

    /**
     * Whose sales it posts: each payment company whose switch is on, from the moment it was first seen on.
     */
    #[\Override]
    public function scope(): AccountingScope
    {
        $mappings = new QuickBooksMappings($this->context->settings);
        $on = $mappings->postingSales();
        $from = [];
        foreach ($mappings->processors() as $name) {
            $key = self::SALES_FROM.$name;
            if (! in_array($name, $on, true)) {
                if ($this->context->store->get($key) !== null) {
                    $this->context->store->forget($key);
                }

                continue;
            }
            $since = $this->context->store->get($key);
            if (! is_int($since)) {
                $since = $this->clock->now()->getTimestamp();
                $this->context->store->put($key, $since);
            }
            $from[$name] = new \DateTimeImmutable('@'.$since);
        }

        $realm = $this->context->store->get(QuickBooksConnection::FIRST_REALM);

        return new AccountingScope($from, is_string($realm) ? $realm : '');
    }

    /**
     * Post one record.
     *
     * @param  AccountingRecord  $record  The record.
     */
    #[\Override]
    public function post(AccountingRecord $record): AccountingPosted|Refusal
    {
        $company = $this->connection->company($this->context, $this->clock);
        if ($company instanceof Refusal) {
            return $company;
        }

        $posted = $this->postings->post($record, $company, new QuickBooksMappings($this->context->settings));
        if ($posted instanceof Refusal && str_starts_with($posted->devMessage, QuickBooksFault::CONNECTION_REFUSED)) {
            // QuickBooks refused the token: the connection is refused, so the core tries nothing until it is connected again.
            $this->context->store->put(QuickBooksConnection::REFUSED, $posted->message);
        }

        return $posted;
    }

    /**
     * Whether an object is still in QuickBooks.
     *
     * @param  AccountingVoided  $posted  The object.
     */
    #[\Override]
    public function stillThere(AccountingVoided $posted): bool|Refusal
    {
        $company = $this->connection->company($this->context, $this->clock);

        return $company instanceof Refusal ? $company : $this->postings->stillThere($posted, $company);
    }

    /**
     * The entries a company's own connection wrote in its clearing account over a period (QBO-9): its sales
     * receipts into it, and its refund receipts out of it, each with the reference its private note or its
     * number carries. Which reference Intuit's own connections write is to confirm (SANDBOX_CHECKS.md).
     *
     * @param  string  $paymentPlugin  The payment plugin's name.
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     * @return list<AccountingFeedEntry>|Refusal
     */
    #[\Override]
    public function feed(string $paymentPlugin, string $from, string $to): array|Refusal
    {
        $clearing = (new QuickBooksMappings($this->context->settings))->processor($paymentPlugin)['clearingAccount'];
        if ($clearing === null) {
            return new Refusal(RefusalCode::NotFound, "No clearing account is mapped for {$paymentPlugin}, so its feed is not read.", 'The processors map names no clearing account for the company.');
        }
        $company = $this->connection->company($this->context, $this->clock);
        if ($company instanceof Refusal) {
            return $company;
        }
        $entries = [];
        foreach (['SalesReceipt' => 1, 'RefundReceipt' => -1] as $entity => $sign) {
            $rows = $this->api->query($company, $entity, 'TxnDate >= '.QuickBooksApi::quote($from).' AND TxnDate <= '.QuickBooksApi::quote($to), 5000);
            if ($rows instanceof QuickBooksFault) {
                return $rows->refusal();
            }
            foreach ($rows as $row) {
                if ((string) ($row['DepositToAccountRef']['value'] ?? '') !== $clearing->id || str_starts_with((string) ($row['DocNumber'] ?? ''), 'MH')) {
                    continue;
                }
                $currency = (string) ($row['CurrencyRef']['value'] ?? 'USD');
                $amount = QuickBooksApi::minorOf($row['TotalAmt'] ?? null, $currency);
                if ($amount === null || ! is_scalar($row['Id'] ?? null)) {
                    continue;
                }
                $reference = trim((string) ($row['PaymentRefNum'] ?? ''));
                if ($reference === '' && preg_match('/[A-Za-z0-9]{16,}/', (string) ($row['PrivateNote'] ?? ''), $found) === 1) {
                    $reference = $found[0];
                }
                $entries[] = new AccountingFeedEntry((string) $row['Id'], (string) ($row['TxnDate'] ?? $from), $sign * $amount, $currency, $reference === '' ? null : $reference);
            }
        }

        return $entries;
    }

    /**
     * The balance of each clearing account of a company whose sales it posts (QBO-8).
     *
     * @return list<AccountingBalance>|Refusal
     */
    #[\Override]
    public function balances(): array|Refusal
    {
        $mappings = new QuickBooksMappings($this->context->settings);
        $company = $this->connection->company($this->context, $this->clock);
        if ($company instanceof Refusal) {
            return $company;
        }
        $balances = [];
        foreach ($mappings->postingSales() as $name) {
            $clearing = $mappings->processor($name)['clearingAccount'];
            if ($clearing === null) {
                continue;
            }
            $read = $this->api->call($company, 'GET', 'account/'.rawurlencode($clearing->id));
            if ($read instanceof QuickBooksFault) {
                return $read->refusal();
            }
            $currency = (string) ($read['Account']['CurrencyRef']['value'] ?? 'USD');
            $amount = QuickBooksApi::minorOf($read['Account']['CurrentBalance'] ?? null, $currency);
            if ($amount !== null) {
                $balances[] = new AccountingBalance($name, $amount, $currency);
            }
        }

        return $balances;
    }

    /**
     * The address an admin grants access at.
     *
     * @param  string  $state  The state.
     * @param  string  $returnAddress  The return address.
     */
    #[\Override]
    public function authorizationAddress(string $state, string $returnAddress): string|Refusal
    {
        return $this->connection->authorizationAddress($this->context, $state, $returnAddress);
    }

    /**
     * Exchange what came back.
     *
     * @param  OAuthReturn  $returned  What came back.
     */
    #[\Override]
    public function finishConnection(OAuthReturn $returned): true|Refusal
    {
        return $this->connection->finish($this->context, $returned, $this->clock);
    }

    /**
     * Renew the tokens now, where it is connected.
     */
    #[\Override]
    public function renewConnection(): true|Refusal
    {
        if (! $this->connection->connected($this->context)) {
            return true;
        }
        $company = $this->connection->company($this->context, $this->clock, true);

        return $company instanceof Refusal ? new Refusal(RefusalCode::Unavailable, $company->message, $company->devMessage) : true;
    }

    /**
     * Revoke and forget the tokens.
     */
    #[\Override]
    public function disconnect(): true|Refusal
    {
        return $this->connection->disconnect($this->context);
    }

    /**
     * Whether it holds tokens.
     */
    #[\Override]
    public function connected(): bool
    {
        return $this->connection->connected($this->context);
    }

    /**
     * One of its lists, read from the company.
     *
     * @param  string  $list  The list.
     * @param  ?string  $search  The words.
     * @return list<SettingChoice>|Refusal
     */
    #[\Override]
    public function listOptions(string $list, ?string $search): array|Refusal
    {
        $asked = self::LISTS[$list] ?? null;
        if ($asked === null) {
            return new Refusal(RefusalCode::NotFound, 'This plugin has no such list.', 'No list '.$list.'.');
        }
        $company = $this->connection->company($this->context, $this->clock);
        if ($company instanceof Refusal) {
            return new Refusal(RefusalCode::Unavailable, $company->message, $company->devMessage);
        }
        [$entity, $where] = $asked;
        $rows = $this->api->query($company, $entity, trim($where.($where === '' ? '' : ' AND ').'Active = true'), self::MOST);
        if ($rows instanceof QuickBooksFault) {
            return new Refusal(RefusalCode::Unavailable, $rows->words(), 'QuickBooks refused the list.');
        }
        $choices = [];
        foreach ($rows as $row) {
            $name = (string) ($row['FullyQualifiedName'] ?? $row['DisplayName'] ?? $row['Name'] ?? '');
            if (! is_scalar($row['Id'] ?? null) || $name === '' || ($search !== null && mb_stripos($name, $search) === false)) {
                continue;
            }
            $choices[] = new SettingChoice((string) $row['Id'], mb_substr($name, 0, SettingChoice::MAX_LENGTH));
        }

        return $choices;
    }

    /**
     * The details it gives of itself: whether it is connected, the company's name and since when, from its store alone;
     * never the company's id.
     *
     * @return list<PluginFact>
     */
    #[\Override]
    public function details(): array
    {
        $facts = [];
        $name = $this->context->store->get(QuickBooksConnection::COMPANY_NAME);
        $since = $this->context->store->get(QuickBooksConnection::CONNECTED_AT);
        if ($this->connection->connected($this->context)) {
            $facts[] = new PluginFact('Connection', 'Connected'.(is_string($name) && $name !== '' ? ' to '.$name : '').($this->context->settings->boolean('sandbox') === true ? ', a sandbox company' : ''), is_int($since) ? new \DateTimeImmutable('@'.$since) : null);
        }
        $on = (new QuickBooksMappings($this->context->settings))->postingSales();
        $facts[] = new PluginFact('Posts sales of', $on === [] ? 'No payment company: each company\'s own QuickBooks connection is matched' : implode(', ', $on));

        return $facts;
    }

    /**
     * The problems that stop part of its work: not connected, a renewal refused, a mapping unset.
     *
     * @return list<PluginProblem>
     */
    #[\Override]
    public function problems(): array
    {
        $problems = [];
        $refused = $this->context->store->get(QuickBooksConnection::REFUSED);
        if (! $this->connection->connected($this->context) && ! is_string($refused)) {
            $problems[] = new PluginProblem('Not connected', 'Press Connect and grant this system access to the company. Nothing is posted until it is connected.');
        }
        if (is_string($refused)) {
            $problems[] = new PluginProblem('Connection refused', 'QuickBooks refused to renew the connection. Connect again.');
        }
        $mappings = new QuickBooksMappings($this->context->settings);
        $unset = [];
        foreach (['cash', 'check', 'transfer'] as $method) {
            if ($mappings->deposit($method)['account'] === null) {
                $unset[] = 'the account for '.$method;
            }
        }
        foreach (['creditAccount' => 'the credit liability', 'instructorPayAccount' => 'the pay account', 'reimbursementAccount' => 'the reimbursement account'] as $key => $words) {
            if ($mappings->account($key) === null) {
                $unset[] = $words;
            }
        }
        foreach ($mappings->postingSales() as $name) {
            $processor = $mappings->processor($name);
            if ($processor['clearingAccount'] === null || $processor['bankAccount'] === null || $processor['feeAccount'] === null || $processor['disputesAccount'] === null) {
                $unset[] = $name.'\'s accounts';
            }
        }
        if ($unset !== []) {
            $problems[] = new PluginProblem('Mappings unset', mb_substr('Pick '.implode(', ', $unset).'. A record that needs one waits until it is set.', 0, 300));
        }

        return array_slice($problems, 0, PluginProblem::MOST);
    }
}
