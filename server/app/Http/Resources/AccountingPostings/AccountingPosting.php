<?php

declare(strict_types=1);

namespace App\Http\Resources\AccountingPostings;

use App\Enums\Accounting\AccountingPayeeType;
use App\Enums\Accounting\AccountingPostingState;
use App\Enums\Accounting\AccountingRecordType;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Contract\StringFormat;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Support\Accounting\AccountingPostingRow;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\NotARecord;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * One record of money's posting to the books (PAY-15, QBO-5, QBO-6): what the record is,
 * where it stands, its tries and last refusal in the books' words, what the books made of it, and the
 * customer or vendor it posts to.
 */
#[Example(['id' => 'Bs5kD8tL', 'recordType' => 'payment', 'recordId' => 'Fy7nG3wR', 'day' => '2030-05-04', 'payeeType' => 'customer', 'paymentPlugin' => 'Sample Pay', 'state' => 'posted', 'tries' => 1, 'nextTryAt' => null, 'lastFaultCode' => null, 'lastFaultWords' => null, 'externalType' => 'SalesReceipt', 'externalId' => '8812', 'externalLink' => 'https://books.example.org/receipts/8812', 'docNumber' => 'MH-Fy7nG3wR', 'postedAt' => '2030-05-04T18:35:00Z', 'createdAt' => '2030-01-15T14:05:00Z'])]
#[NotARecord('externalId', 'The id is the books\' own for the object the posting made, and names no record here.')]
#[NotARecord('recordId', 'The id of a record of any of several types, which recordType names; a move of credit has an id of the posting\'s own.')]
final readonly class AccountingPosting
{
    /**
     * @param  PublicId  $id  Its id.
     * @param  AccountingRecordType  $recordType  What the record is.
     * @param  string  $recordId  The record's id: a payment's, a refund's, a payment to a person's and so on, under its own type; for a move of credit a key of its own.
     * @param  string  $day  The record's day, `Y-m-d`, where the organization is.
     * @param  Money  $amount  What it moved.
     * @param  ?Reference  $person  The person it is of; null for none.
     * @param  ?AccountingPayeeType  $payeeType  What its person is in the books for this record: a customer, or a vendor for a person payment; null for a posting no person is of.
     * @param  ?AccountingPayeeLine  $payee  The customer or vendor it posts to, at its accounting plugin; null where it has no person, or the person has none there yet.
     * @param  ?string  $paymentPlugin  The payment plugin the money went through, by its name; null for money taken by hand.
     * @param  AccountingPostingState  $state  Where it stands.
     * @param  int  $tries  How many times it was tried.
     * @param  ?\DateTimeInterface  $nextTryAt  When the job tries it again, for one that failed; null otherwise.
     * @param  ?RefusalCode  $lastFaultCode  The code of its last refusal, a key of x-catalogues.refusalCodes; null where it has none since it was last posted.
     * @param  ?string  $lastFaultWords  Its last refusal, in the books' own words; null where it has none.
     * @param  ?string  $externalType  The books' type of the object it made; null until posted.
     * @param  ?string  $externalId  The books' id of it; null until posted.
     * @param  ?string  $externalLink  The address a person opens it at in the books; null for none.
     * @param  ?string  $docNumber  The short key it carries in the books; null for none.
     * @param  ?\DateTimeInterface  $postedAt  When it was posted; null until it is.
     * @param  \DateTimeInterface  $createdAt  When it was first tried.
     */
    public function __construct(
        public PublicId $id,
        public AccountingRecordType $recordType,
        public string $recordId,
        public string $day,
        public Money $amount,
        #[References('person')] public ?Reference $person,
        public ?AccountingPayeeType $payeeType,
        public ?AccountingPayeeLine $payee,
        public ?string $paymentPlugin,
        public AccountingPostingState $state,
        public int $tries,
        public ?\DateTimeInterface $nextTryAt,
        public ?RefusalCode $lastFaultCode,
        public ?string $lastFaultWords,
        public ?string $externalType,
        public ?string $externalId,
        #[Format(StringFormat::Uri)] public ?string $externalLink,
        public ?string $docNumber,
        public ?\DateTimeInterface $postedAt,
        public \DateTimeInterface $createdAt,
    ) {}

    /**
     * The answer for a posting.
     *
     * @param  AccountingPostingRow  $row  The posting.
     * @param  ?Person  $person  The person it is of.
     * @param  ?AccountingPayeeLine  $payee  The customer or vendor it posts to; null for none.
     */
    public static function of(AccountingPostingRow $row, ?Person $person, ?AccountingPayeeLine $payee): self
    {
        $id = PublicId::fromText($row->publicId);
        if (! $id instanceof PublicId) {
            throw new \LogicException('A posting holds the id its store made.');
        }

        return new self($id, $row->recordType, $row->recordId, $row->day, new Money($row->amount, $row->currency), Reference::ofAny($person), $row->personKey === null ? null : $row->recordType->payeeType(), $payee, $row->paymentPlugin, $row->state, $row->tries, $row->nextTryAt, $row->lastFaultCode, $row->lastFaultWords, $row->externalType, $row->externalId, $row->externalLink, $row->docNumber, $row->postedAt, $row->createdAt);
    }
}
