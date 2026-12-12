<?php

declare(strict_types=1);

namespace Plugins\QuickBooks;

use App\Contracts\Capabilities\AccountingLine;
use App\Contracts\Capabilities\AccountingParty;
use App\Contracts\Capabilities\AccountingPayee;
use App\Contracts\Capabilities\AccountingPosted;
use App\Contracts\Capabilities\AccountingRecord;
use App\Contracts\Capabilities\AccountingVoided;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\SettingChoice;
use App\Enums\Accounting\AccountingPayeeType;
use App\Enums\Accounting\AccountingRecordType;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Payments\PaymentSettlementItemType;
use App\Support\Refusal;

/**
 * What the plugin posts to QuickBooks for each record (docs/design.md QBO-3, QBO-4, QBO-5, QBO-8, QBO-10;
 * section 21, Intuit's entity documentation):
 *
 * - a payment or a sale read in as a SalesReceipt, a refund as a RefundReceipt, each line on the product or
 *   service its ledger account maps to, to a Customer of the payer, into the method's account or, for a
 *   payment company whose sales it posts, that company's clearing account;
 * - a move of credit, and a reimbursement given as credit, as a JournalEntry;
 * - a payment to a person as a Purchase to their Vendor, paid from the method's account, its pay on the pay
 *   account and each reimbursement on the expense account its approval named, each receipt picture attached;
 * - a payout as a JournalEntry of its fees and disputes against the clearing account, and a Transfer of its
 *   net between the clearing account and the bank;
 * - a void as the void of a sales receipt, or the deletion of any other object; one already gone is done.
 *
 * Nothing is posted twice (QBO-10): before a create, the object is looked up by the record's short key in
 * DocNumber, or for a Transfer, which has none, by day and amount with the key in its private note; every
 * create carries a request id made from the posting's id; the private note holds the record's references.
 */
final readonly class QuickBooksPostings
{
    /** The prefix of every short key, so a key of this system's is told from one a person typed. */
    private const string KEY_PREFIX = 'MH';

    /** The most characters of DocNumber (to confirm: SANDBOX_CHECKS.md). */
    public const int DOC_NUMBER_LENGTH = 21;

    /**
     * @param  QuickBooksApi  $api  The API.
     */
    public function __construct(private QuickBooksApi $api) {}

    /**
     * The short key of a record: the prefix, a letter for its type, and a hash of its reference, 20 characters.
     *
     * @param  AccountingRecord  $record  The record.
     */
    public static function docNumber(AccountingRecord $record): string
    {
        $letter = match ($record->type) {
            AccountingRecordType::Payment => 'P',
            AccountingRecordType::Refund => 'R',
            AccountingRecordType::CreditMove => 'C',
            AccountingRecordType::ExternalSale => 'S',
            AccountingRecordType::ExternalSaleRefund => 'T',
            AccountingRecordType::PersonPayment => 'I',
            AccountingRecordType::PersonPaymentVoid => 'J',
            AccountingRecordType::ReimbursementCredit => 'E',
            AccountingRecordType::ReimbursementCreditVoid => 'F',
            AccountingRecordType::Payout => 'O',
        };

        return self::KEY_PREFIX.$letter.strtoupper(substr(hash('sha256', $record->referenceId), 0, 17));
    }

    /**
     * Post a record.
     *
     * @param  AccountingRecord  $record  The record.
     * @param  QuickBooksCompany  $company  The company.
     * @param  QuickBooksMappings  $mappings  The mappings.
     * @return AccountingPosted|Refusal A refusal with code `needsPerson` naming a mapping unset, a vendor to pick or QuickBooks' words; `unavailable` for one that may pass later.
     *
     * @throws PluginTimedOut When QuickBooks cannot be reached in time.
     */
    public function post(AccountingRecord $record, QuickBooksCompany $company, QuickBooksMappings $mappings): AccountingPosted|Refusal
    {
        if ($record->type->voided() !== null) {
            return $this->void($record, $company);
        }

        return match ($record->type) {
            AccountingRecordType::Payment, AccountingRecordType::ExternalSale => $this->receipt('SalesReceipt', $record, $company, $mappings),
            AccountingRecordType::Refund, AccountingRecordType::ExternalSaleRefund => $this->receipt('RefundReceipt', $record, $company, $mappings),
            AccountingRecordType::CreditMove, AccountingRecordType::ReimbursementCredit => $this->journal($record, $company, $mappings),
            AccountingRecordType::PersonPayment => $this->purchase($record, $company, $mappings),
            AccountingRecordType::Payout => $this->payout($record, $company, $mappings),
            default => new Refusal(RefusalCode::NeedsPerson, 'This type of record is not posted.', 'No posting is made for '.$record->type->value.'.'),
        };
    }

    /**
     * Whether an object is still in QuickBooks: read by its id; one QuickBooks answers deleted is gone.
     *
     * @param  AccountingVoided  $posted  The object.
     * @param  QuickBooksCompany  $company  The company.
     * @return bool|Refusal A refusal with code `unavailable` for any other fault.
     *
     * @throws PluginTimedOut When QuickBooks cannot be reached in time.
     */
    public function exists(AccountingVoided $posted, QuickBooksCompany $company): bool|Refusal
    {
        $response = $this->api->call($company, 'GET', strtolower($posted->externalType).'/'.rawurlencode($posted->externalId));
        if ($response instanceof QuickBooksFault) {
            return $response->deleted() || $response->status === 404 ? false : new Refusal(RefusalCode::Unavailable, $response->words(), 'QuickBooks could not be asked.');
        }
        $object = $response[$posted->externalType] ?? null;

        return is_array($object) && ($object['status'] ?? null) !== 'Deleted';
    }

    /**
     * A sales receipt or a refund receipt.
     *
     * @param  string  $entity  SalesReceipt or RefundReceipt.
     * @param  AccountingRecord  $record  The record.
     * @param  QuickBooksCompany  $company  The company.
     * @param  QuickBooksMappings  $mappings  The mappings.
     */
    private function receipt(string $entity, AccountingRecord $record, QuickBooksCompany $company, QuickBooksMappings $mappings): AccountingPosted|Refusal
    {
        $found = $this->found($entity, $record, $company);
        if ($found !== null) {
            return $found;
        }
        if ($record->paymentPlugin !== null && $record->method === null) {
            $processor = $mappings->processor($record->paymentPlugin);
            $account = $processor['clearingAccount'];
            $method = null;
            if ($account === null) {
                return self::unmapped('processors', "{$record->paymentPlugin}'s clearing account");
            }
        } else {
            $deposit = $mappings->deposit($record->method ?? 'cash');
            $account = $deposit['account'];
            $method = $deposit['paymentMethod'];
            if ($account === null) {
                return self::unmapped('paymentMethodAccounts', "the account for {$record->method}");
            }
        }
        $lines = [];
        foreach ($record->lines as $line) {
            $item = $mappings->item($line->account, $line->taxName);
            if ($item === null) {
                return $line->taxName === null ? self::unmapped('lineItems', $line->account) : self::unmapped('taxAccounts', $line->taxName);
            }
            $amount = QuickBooksApi::amount($line->amount, $record->currency);
            $lines[] = ['Amount' => $amount, 'DetailType' => 'SalesItemLineDetail', 'Description' => mb_substr($line->words, 0, 4000), 'SalesItemLineDetail' => ['ItemRef' => ['value' => $item->id], 'Qty' => 1, 'UnitPrice' => $amount]];
        }
        $payees = [];
        $customer = null;
        if ($record->party !== null) {
            $customer = $this->customer($record->party, $company, $record);
            if ($customer instanceof Refusal) {
                return $customer;
            }
            $payees[] = $customer;
        }
        $body = [
            ...$this->heading($record),
            'DepositToAccountRef' => ['value' => $account->id],
            'Line' => $lines,
        ];
        if ($customer !== null) {
            $body['CustomerRef'] = ['value' => $customer->reference];
        }
        if ($method !== null) {
            $body['PaymentMethodRef'] = ['value' => $method->id];
        }
        if ($record->methodReference !== null) {
            $body['PaymentRefNum'] = mb_substr($record->methodReference, 0, 21);
        }

        return $this->create($entity, $body, $record, $company, $payees);
    }

    /**
     * A journal entry: a move of credit, or a reimbursement given as credit.
     *
     * @param  AccountingRecord  $record  The record.
     * @param  QuickBooksCompany  $company  The company.
     * @param  QuickBooksMappings  $mappings  The mappings.
     */
    private function journal(AccountingRecord $record, QuickBooksCompany $company, QuickBooksMappings $mappings): AccountingPosted|Refusal
    {
        $found = $this->found('JournalEntry', $record, $company);
        if ($found instanceof AccountingPosted) {
            return $this->attached('JournalEntry', $found, $record, $company);
        }
        if ($found !== null) {
            return $found;
        }
        $credit = $mappings->account('creditAccount');
        if ($credit === null) {
            return self::unmapped('creditAccount', 'the liability for members\' credit');
        }
        $payees = [];
        $entity = null;
        if ($record->party !== null) {
            $customer = $this->customer($record->party, $company, $record);
            if ($customer instanceof Refusal) {
                return $customer;
            }
            $payees[] = $customer;
            $entity = ['Type' => 'Customer', 'EntityRef' => ['value' => $customer->reference]];
        }
        $lines = [];
        $sum = 0;
        foreach ($record->lines as $line) {
            if ($line->account === AccountingLine::REIMBURSEMENT) {
                $account = $line->expenseAccount ?? $mappings->account('reimbursementAccount');
                if ($account === null) {
                    return self::unmapped('reimbursementAccount', 'the account of a reimbursement');
                }
                // The expense is a debit, and the credit it is given as is the liability's credit.
                $lines[] = $this->journalLine($record, $account, -$line->amount, $line->words, $entity);
                $lines[] = $this->journalLine($record, $credit, $line->amount, $line->words, $entity);

                continue;
            }
            $account = $line->account === 'Credit' ? $credit : $this->incomeAccountOf($mappings->item($line->account, $line->taxName), $company);
            if ($account instanceof Refusal) {
                return $account;
            }
            if ($account === null) {
                return $line->taxName === null ? self::unmapped('lineItems', $line->account) : self::unmapped('taxAccounts', $line->taxName);
            }
            $lines[] = $this->journalLine($record, $account, $line->amount, $line->words, $entity);
            $sum += $line->amount;
        }
        if ($sum !== 0) {
            // Money that left or came by hand, as a payout of credit does, balances against the method's account.
            $account = $mappings->deposit($record->method ?? 'cash')['account'];
            if ($account === null) {
                return self::unmapped('paymentMethodAccounts', 'the account for '.($record->method ?? 'cash'));
            }
            $lines[] = $this->journalLine($record, $account, -$sum, $record->memo, null);
        }

        $posted = $this->create('JournalEntry', [...$this->heading($record), 'Line' => $lines], $record, $company, $payees);

        return $posted instanceof Refusal ? $posted : $this->attached('JournalEntry', $posted, $record, $company);
    }

    /**
     * A purchase: a payment to a person, to their vendor (QBO-4), with the receipts attached.
     *
     * @param  AccountingRecord  $record  The record.
     * @param  QuickBooksCompany  $company  The company.
     * @param  QuickBooksMappings  $mappings  The mappings.
     */
    private function purchase(AccountingRecord $record, QuickBooksCompany $company, QuickBooksMappings $mappings): AccountingPosted|Refusal
    {
        $found = $this->found('Purchase', $record, $company);
        if ($found instanceof AccountingPosted) {
            return $this->attached('Purchase', $found, $record, $company);
        }
        if ($found !== null) {
            return $found;
        }
        $from = $mappings->paidFrom($record->method ?? 'cash');
        if ($from === null) {
            return self::unmapped('paymentAccounts', 'the account a payment by '.($record->method ?? 'cash').' is paid from');
        }
        if ($record->party === null) {
            return new Refusal(RefusalCode::NeedsPerson, 'The person paid is no longer on file.', 'A purchase names a vendor.');
        }
        $vendor = $this->vendor($record->party, $company, $record);
        if ($vendor instanceof Refusal) {
            return $vendor;
        }
        $lines = [];
        foreach ($record->lines as $line) {
            $account = $line->account === AccountingLine::PAY ? $mappings->account('instructorPayAccount') : ($line->expenseAccount ?? $mappings->account('reimbursementAccount'));
            if ($account === null) {
                return $line->account === AccountingLine::PAY ? self::unmapped('instructorPayAccount', 'the pay account') : self::unmapped('reimbursementAccount', 'the account of a reimbursement');
            }
            $lines[] = ['Amount' => QuickBooksApi::amount($line->amount, $record->currency), 'DetailType' => 'AccountBasedExpenseLineDetail', 'Description' => mb_substr($line->words, 0, 4000), 'AccountBasedExpenseLineDetail' => ['AccountRef' => ['value' => $account->id]]];
        }
        $body = [
            ...$this->heading($record),
            'PaymentType' => $record->method === 'cash' ? 'Cash' : 'Check',
            'AccountRef' => ['value' => $from->id],
            'EntityRef' => ['value' => $vendor->reference, 'type' => 'Vendor'],
            'Line' => $lines,
        ];
        $posted = $this->create('Purchase', $body, $record, $company, [$vendor]);

        return $posted instanceof Refusal ? $posted : $this->attached('Purchase', $posted, $record, $company);
    }

    /**
     * Attach each receipt picture the object does not hold yet (QBO-3), on every try: one a try failed to
     * attach is attached by the next, and none twice. The object's attachments are read first, by its id, and
     * a picture is known by its file name, which carries the record's key.
     *
     * @param  string  $entity  The object's type.
     * @param  AccountingPosted  $posted  The object.
     * @param  AccountingRecord  $record  The record, with its receipts.
     * @param  QuickBooksCompany  $company  The company.
     * @return AccountingPosted|Refusal The object, once every picture is attached; a refusal that retries otherwise.
     */
    private function attached(string $entity, AccountingPosted $posted, AccountingRecord $record, QuickBooksCompany $company): AccountingPosted|Refusal
    {
        if ($record->receipts === []) {
            return $posted;
        }
        $held = $this->api->query($company, 'Attachable', 'AttachableRef.EntityRef.Value = '.QuickBooksApi::quote($posted->externalId), 100);
        if ($held instanceof QuickBooksFault) {
            return $held->refusal();
        }
        $names = array_map(static fn (array $row): string => (string) ($row['FileName'] ?? ''), $held);
        foreach ($record->receipts as $index => $receipt) {
            $name = self::docNumber($record).'-'.$receipt->name;
            if (in_array($name, $names, true)) {
                continue;
            }
            $attached = $this->api->upload($company, ['AttachableRef' => [['EntityRef' => ['type' => $entity, 'value' => $posted->externalId]]], 'FileName' => $name, 'ContentType' => $receipt->contentType, 'Category' => 'Receipt', 'Note' => $record->referenceId], $name, $receipt->contentType, $receipt->bytes, $record->requestKey().'-a'.$index);
            if ($attached instanceof QuickBooksFault && $attached->code !== QuickBooksFault::DUPLICATE_REQUEST) {
                return $attached->refusal();
            }
        }

        return $posted;
    }

    /**
     * A payout (QBO-8): its fees and disputes against the clearing account, then a transfer of its net.
     *
     * @param  AccountingRecord  $record  The record.
     * @param  QuickBooksCompany  $company  The company.
     * @param  QuickBooksMappings  $mappings  The mappings.
     */
    private function payout(AccountingRecord $record, QuickBooksCompany $company, QuickBooksMappings $mappings): AccountingPosted|Refusal
    {
        $processor = $mappings->processor((string) $record->paymentPlugin);
        foreach (['clearingAccount', 'bankAccount', 'feeAccount', 'disputesAccount'] as $field) {
            if ($processor[$field] === null) {
                return self::unmapped('processors', "{$record->paymentPlugin}'s {$field}");
            }
        }
        /** @var array{postSales: bool, clearingAccount: SettingChoice, bankAccount: SettingChoice, feeAccount: SettingChoice, disputesAccount: SettingChoice} $processor */
        $lines = [];
        $out = 0;
        foreach ($record->payoutItems as $item) {
            $words = $item->type->value.' '.$item->providerReference;
            if ($item->fee !== 0) {
                $lines[] = $this->journalLine($record, $processor['feeAccount'], -$item->fee, 'Fee of '.$words, null);
                $out += $item->fee;
            }
            if ($item->type === PaymentSettlementItemType::Payment || $item->type === PaymentSettlementItemType::Refund) {
                continue;
            }
            $account = $item->type === PaymentSettlementItemType::Dispute || $item->type === PaymentSettlementItemType::DisputeReversal ? $processor['disputesAccount'] : $processor['feeAccount'];
            $lines[] = $this->journalLine($record, $account, $item->amount, $words, null);
            $out -= $item->amount;
        }
        $entry = $lines === [] ? null : $this->found('JournalEntry', $record, $company);
        if ($entry instanceof Refusal) {
            return $entry;
        }
        if ($lines !== [] && $entry === null) {
            $lines[] = $this->journalLine($record, $processor['clearingAccount'], $out, 'Fees and disputes of payout '.$record->providerReference, null);
            $made = $this->create('JournalEntry', [...$this->heading($record), 'Line' => $lines], $record, $company, [], '-j');
            if ($made instanceof Refusal) {
                return $made;
            }
        }
        $net = (int) $record->payoutNet;
        $found = $this->foundTransfer($record, $company, $net);
        if ($found instanceof Refusal || $found instanceof AccountingPosted) {
            return $found;
        }
        [$from, $to] = $net >= 0 ? [$processor['clearingAccount'], $processor['bankAccount']] : [$processor['bankAccount'], $processor['clearingAccount']];
        $body = ['TxnDate' => $record->day, 'PrivateNote' => self::note($record), 'FromAccountRef' => ['value' => $from->id], 'ToAccountRef' => ['value' => $to->id], 'Amount' => QuickBooksApi::amount(abs($net), $record->currency)];

        return $this->create('Transfer', $body, $record, $company, [], '-t');
    }

    /**
     * A void: a sales receipt is voided, any other object deleted; one already gone is done, and a stale sync
     * token is read again once.
     *
     * @param  AccountingRecord  $record  The void.
     * @param  QuickBooksCompany  $company  The company.
     */
    private function void(AccountingRecord $record, QuickBooksCompany $company): AccountingPosted|Refusal
    {
        if ($record->voids === null) {
            return new AccountingPosted('', '');
        }
        $path = strtolower($record->voids->externalType);
        for ($try = 0; $try < 2; $try++) {
            $read = $this->api->call($company, 'GET', $path.'/'.rawurlencode($record->voids->externalId));
            if ($read instanceof QuickBooksFault) {
                return $read->deleted() ? new AccountingPosted('', '') : $read->refusal();
            }
            $object = $read[$record->voids->externalType] ?? [];
            $token = is_array($object) ? ($object['SyncToken'] ?? '0') : '0';
            $operation = $record->voids->externalType === 'SalesReceipt' ? 'void' : 'delete';
            $done = $this->api->call($company, 'POST', $path, ['operation' => $operation, 'requestid' => $record->requestKey().'-v'.$try], ['Id' => $record->voids->externalId, 'SyncToken' => (string) $token]);
            if (! $done instanceof QuickBooksFault || $done->deleted()) {
                return new AccountingPosted('', '');
            }
            if ($done->code !== QuickBooksFault::STALE_SYNC_TOKEN) {
                return $done->refusal();
            }
        }

        return new Refusal(RefusalCode::Unavailable, 'QuickBooks kept changing the object while it was voided. It is tried again.', 'Fault 5010 twice.');
    }

    /**
     * The customer of a payer (QBO-3): the one kept, else the one whose name carries the person's id, else one made.
     *
     * @param  AccountingParty  $party  The payer.
     * @param  QuickBooksCompany  $company  The company.
     * @param  AccountingRecord  $record  The record whose attempt makes it, whose request id the create's is made from.
     */
    private function customer(AccountingParty $party, QuickBooksCompany $company, AccountingRecord $record): AccountingPayee|Refusal
    {
        $kept = $party->reference(AccountingPayeeType::Customer);
        if ($kept !== null) {
            return new AccountingPayee($party->personId, AccountingPayeeType::Customer, $kept, $party->name);
        }
        // This system's id of the person is kept in the display name, which a query reads (to confirm: SANDBOX_CHECKS.md).
        $mark = ' (MH '.$party->personId.')';
        $found = $this->api->query($company, 'Customer', 'DisplayName LIKE '.QuickBooksApi::quote('%'.$mark), 2);
        if ($found instanceof QuickBooksFault) {
            return $found->refusal();
        }
        if ($found !== [] && is_scalar($found[0]['Id'] ?? null)) {
            return new AccountingPayee($party->personId, AccountingPayeeType::Customer, (string) $found[0]['Id'], (string) ($found[0]['DisplayName'] ?? $party->name));
        }
        $name = mb_substr($party->name, 0, 100 - mb_strlen($mark)).$mark;
        $body = ['DisplayName' => $name, 'GivenName' => mb_substr($party->name, 0, 100)];
        if ($party->email !== null) {
            $body['PrimaryEmailAddr'] = ['Address' => $party->email];
        }
        $made = $this->api->call($company, 'POST', 'customer', ['requestid' => $record->requestKey().'-cu'], $body);
        if ($made instanceof QuickBooksFault) {
            return $made->refusal();
        }

        return new AccountingPayee($party->personId, AccountingPayeeType::Customer, (string) ($made['Customer']['Id'] ?? ''), $name);
    }

    /**
     * The vendor of a person paid (QBO-4): the one kept, else one made with 1099 tracking. Where a vendor of
     * the name exists, none is matched by itself: the treasurer picks it, or another.
     *
     * @param  AccountingParty  $party  The person paid.
     * @param  QuickBooksCompany  $company  The company.
     * @param  AccountingRecord  $record  The record whose attempt makes it, whose request id the create's is made from.
     */
    private function vendor(AccountingParty $party, QuickBooksCompany $company, AccountingRecord $record): AccountingPayee|Refusal
    {
        $kept = $party->reference(AccountingPayeeType::Vendor);
        if ($kept !== null) {
            return new AccountingPayee($party->personId, AccountingPayeeType::Vendor, $kept, $party->name);
        }
        $name = mb_substr($party->name, 0, 100);
        $found = $this->api->query($company, 'Vendor', 'DisplayName = '.QuickBooksApi::quote($name), 2);
        if ($found instanceof QuickBooksFault) {
            return $found->refusal();
        }
        if ($found !== []) {
            return new Refusal(RefusalCode::NeedsPerson, "QuickBooks already has a vendor named {$name}. Pick the vendor on the person's page, then Retry.", 'A vendor of the name exists (QBO-4).');
        }
        $body = ['DisplayName' => $name, 'Vendor1099' => true];
        if ($party->email !== null) {
            $body['PrimaryEmailAddr'] = ['Address' => $party->email];
        }
        $made = $this->api->call($company, 'POST', 'vendor', ['requestid' => $record->requestKey().'-ve'], $body);
        if ($made instanceof QuickBooksFault) {
            return $made->code === QuickBooksFault::DUPLICATE_NAME
                ? new Refusal(RefusalCode::NeedsPerson, "QuickBooks already uses the name {$name}. Pick the vendor on the person's page, then Retry.", 'Fault 6240.')
                : $made->refusal();
        }

        return new AccountingPayee($party->personId, AccountingPayeeType::Vendor, (string) ($made['Vendor']['Id'] ?? ''), $name);
    }

    /**
     * The income account of a product or service, which a journal entry posts to.
     *
     * @param  ?SettingChoice  $item  The item; null where unmapped.
     * @param  QuickBooksCompany  $company  The company.
     */
    private function incomeAccountOf(?SettingChoice $item, QuickBooksCompany $company): SettingChoice|Refusal|null
    {
        if ($item === null) {
            return null;
        }
        $read = $this->api->call($company, 'GET', 'item/'.rawurlencode($item->id));
        if ($read instanceof QuickBooksFault) {
            return $read->refusal();
        }
        $account = $read['Item']['IncomeAccountRef'] ?? null;

        return is_array($account) && is_scalar($account['value'] ?? null) ? new SettingChoice((string) $account['value'], (string) ($account['name'] ?? $item->name)) : null;
    }

    /**
     * An earlier try's object of a record, by its short key; null where none. A lookup QuickBooks refused is a
     * refusal, never taken as none: a create after it could post the record twice.
     *
     * @param  string  $entity  The entity.
     * @param  AccountingRecord  $record  The record.
     * @param  QuickBooksCompany  $company  The company.
     */
    private function found(string $entity, AccountingRecord $record, QuickBooksCompany $company): AccountingPosted|Refusal|null
    {
        $rows = $this->api->query($company, $entity, 'DocNumber = '.QuickBooksApi::quote(self::docNumber($record)), 2);
        if ($rows instanceof QuickBooksFault) {
            $refused = $rows->refusal();

            return $refused->code === RefusalCode::NeedsPerson ? $refused : new Refusal(RefusalCode::Unavailable, $refused->message, $refused->devMessage.' The lookup by the short key was refused, so nothing is made.');
        }
        if ($rows === [] || ! is_scalar($rows[0]['Id'] ?? null)) {
            return null;
        }
        $id = (string) $rows[0]['Id'];

        return new AccountingPosted($entity, $id, $company->link($entity, $id), self::docNumber($record));
    }

    /**
     * An earlier try's transfer of a payout: one of its day and amount whose private note holds its key.
     *
     * @param  AccountingRecord  $record  The payout.
     * @param  QuickBooksCompany  $company  The company.
     * @param  int  $net  Its net.
     */
    private function foundTransfer(AccountingRecord $record, QuickBooksCompany $company, int $net): AccountingPosted|Refusal|null
    {
        $rows = $this->api->query($company, 'Transfer', 'TxnDate = '.QuickBooksApi::quote($record->day), 100);
        if ($rows instanceof QuickBooksFault) {
            return $rows->refusal();
        }
        foreach ($rows as $row) {
            if (str_contains((string) ($row['PrivateNote'] ?? ''), self::docNumber($record)) && QuickBooksApi::minorOf($row['Amount'] ?? null, $record->currency) === abs($net) && is_scalar($row['Id'] ?? null)) {
                return new AccountingPosted('Transfer', (string) $row['Id'], $company->link('Transfer', (string) $row['Id']), self::docNumber($record));
            }
        }

        return null;
    }

    /**
     * Make an object, with a request id from the posting's id.
     *
     * @param  string  $entity  The entity.
     * @param  array<string, mixed>  $body  Its body.
     * @param  AccountingRecord  $record  The record.
     * @param  QuickBooksCompany  $company  The company.
     * @param  list<AccountingPayee>  $payees  The people it made or found.
     * @param  string  $suffix  What sets this create's request id apart from the record's others.
     */
    private function create(string $entity, array $body, AccountingRecord $record, QuickBooksCompany $company, array $payees, string $suffix = ''): AccountingPosted|Refusal
    {
        $made = $this->api->call($company, 'POST', strtolower($entity), ['requestid' => $record->requestKey().$suffix], $body);
        if ($made instanceof QuickBooksFault) {
            return $made->refusal();
        }
        $id = $made[$entity]['Id'] ?? null;
        if (! is_scalar($id)) {
            return new Refusal(RefusalCode::Unavailable, 'QuickBooks answered without the object\'s id.', 'No Id in the answer.');
        }

        return new AccountingPosted($entity, (string) $id, $company->link($entity, (string) $id), self::docNumber($record), $payees);
    }

    /**
     * The heading of a transaction: its short key, its day and its private note.
     *
     * @param  AccountingRecord  $record  The record.
     * @return array<string, string>
     */
    private function heading(AccountingRecord $record): array
    {
        return ['DocNumber' => self::docNumber($record), 'TxnDate' => $record->day, 'PrivateNote' => self::note($record)];
    }

    /**
     * The private note: the short key, this system's reference, and the payment company's.
     *
     * @param  AccountingRecord  $record  The record.
     */
    private static function note(AccountingRecord $record): string
    {
        return mb_substr(self::docNumber($record).' '.$record->referenceId.($record->providerReference === null ? '' : ' '.$record->providerReference).' '.$record->memo, 0, 4000);
    }

    /**
     * One journal line: an amount above nothing is a credit, below a debit.
     *
     * @param  AccountingRecord  $record  The record.
     * @param  SettingChoice  $account  The account.
     * @param  int  $amount  The amount, in minor units.
     * @param  string  $words  What it is.
     * @param  ?array<string, mixed>  $entity  The customer it names; null for none.
     * @return array<string, mixed>
     */
    private function journalLine(AccountingRecord $record, SettingChoice $account, int $amount, string $words, ?array $entity): array
    {
        $detail = ['PostingType' => $amount >= 0 ? 'Credit' : 'Debit', 'AccountRef' => ['value' => $account->id]];
        if ($entity !== null) {
            $detail['Entity'] = $entity;
        }

        return ['Amount' => QuickBooksApi::amount(abs($amount), $record->currency), 'DetailType' => 'JournalEntryLineDetail', 'Description' => mb_substr($words, 0, 4000), 'JournalEntryLineDetail' => $detail];
    }

    /**
     * The refusal for a mapping unset.
     *
     * @param  string  $setting  The setting.
     * @param  string  $what  What in it.
     */
    private static function unmapped(string $setting, string $what): Refusal
    {
        return new Refusal(RefusalCode::NeedsPerson, "Map {$what} on the QuickBooks plugin's page ({$setting}), then Retry.", "The mapping {$setting} is unset for {$what}.");
    }
}
