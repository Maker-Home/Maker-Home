<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Accounting\AccountingRecordType;

/**
 * One record of money as the core hands it to the books (docs/design.md PAY-15, QBO-3, QBO-8): what it is,
 * this system's reference for it, its day and currency, its lines by the plain file's accounts, how it was
 * paid, who it is of, and for a void what it takes back. The plugin finds an earlier try's object by the
 * record's reference (QBO-10); each attempt carries a request id of its own, which a retry of a lost answer
 * repeats and Post again replaces, so a repeat is answered as the first and a post again makes a new object.
 */
final readonly class AccountingRecord
{
    /**
     * @param  AccountingRecordType  $type  What it is.
     * @param  string  $referenceId  This system's reference for the record, stable across tries, such as `payment:<id>`.
     * @param  string  $postingId  The posting's own id.
     * @param  string  $day  The day it counts on, `Y-m-d`, in the organization's time zone.
     * @param  string  $currency  Its currency.
     * @param  list<AccountingLine>  $lines  Its lines; they add up to what moved.
     * @param  string  $memo  What it is, for a person reading the books.
     * @param  ?string  $method  How money moved by hand: cash, check or transfer; null for a payment company's.
     * @param  ?string  $paymentPlugin  The payment plugin's name, for money that moved through one; null otherwise.
     * @param  ?string  $providerReference  The payment company's own id for it; null for none.
     * @param  ?string  $methodReference  The check's number or the transfer's reference; null for none.
     * @param  ?AccountingParty  $party  Who it is of; null for none, as a sale read in with no customer.
     * @param  ?AccountingVoided  $voids  For a void, what its record's posting made; null otherwise.
     * @param  list<AccountingReceipt>  $receipts  For a reimbursement, its receipt pictures.
     * @param  list<AccountingPayoutItem>  $payoutItems  For a payout, its items.
     * @param  ?int  $payoutNet  For a payout, what it paid out, in minor units; below nothing where it took back more.
     * @param  ?string  $requestId  The request id of this attempt; the posting's id where null.
     */
    public function __construct(
        public AccountingRecordType $type,
        public string $referenceId,
        public string $postingId,
        public string $day,
        public string $currency,
        public array $lines,
        public string $memo,
        public ?string $method = null,
        public ?string $paymentPlugin = null,
        public ?string $providerReference = null,
        public ?string $methodReference = null,
        public ?AccountingParty $party = null,
        public ?AccountingVoided $voids = null,
        public array $receipts = [],
        public array $payoutItems = [],
        public ?int $payoutNet = null,
        public ?string $requestId = null,
    ) {}

    /**
     * The request id of this attempt, at most 30 characters, from which the plugin makes each call's own.
     */
    public function requestKey(): string
    {
        return $this->requestId ?? $this->postingId;
    }

    /**
     * The same record, of a party with the ids the books gave them.
     *
     * @param  ?AccountingParty  $party  The party.
     */
    public function withParty(?AccountingParty $party): self
    {
        return new self($this->type, $this->referenceId, $this->postingId, $this->day, $this->currency, $this->lines, $this->memo, $this->method, $this->paymentPlugin, $this->providerReference, $this->methodReference, $party, $this->voids, $this->receipts, $this->payoutItems, $this->payoutNet, $this->requestId);
    }

    /**
     * The same record, for an attempt with its own request id.
     *
     * @param  string  $requestId  The attempt's request id.
     */
    public function withRequestId(string $requestId): self
    {
        return new self($this->type, $this->referenceId, $this->postingId, $this->day, $this->currency, $this->lines, $this->memo, $this->method, $this->paymentPlugin, $this->providerReference, $this->methodReference, $this->party, $this->voids, $this->receipts, $this->payoutItems, $this->payoutNet, $requestId);
    }

    /**
     * What its lines add up to, in minor units.
     */
    public function total(): int
    {
        return array_sum(array_map(static fn (AccountingLine $line): int => $line->amount, $this->lines));
    }
}
