<?php

declare(strict_types=1);

namespace App\Support\Accounting;

use App\Enums\Accounting\AccountingPostingState;
use App\Enums\Accounting\AccountingRecordType;
use App\Enums\Catalogue\RefusalCode;

/**
 * One posting of a record of money to the books, as its working table keeps it (PAY-15).
 */
final readonly class AccountingPostingRow
{
    /**
     * @param  int  $key  Its row key, which never leaves the server.
     * @param  string  $publicId  Its id, the key of each try.
     * @param  int  $pluginKey  The accounting plugin's row key.
     * @param  AccountingRecordType  $recordType  What the record is.
     * @param  string  $recordId  This system's id of the record: its public id, or for a move of credit a key of its own.
     * @param  string  $day  The record's day, `Y-m-d`.
     * @param  string  $currency  Its currency.
     * @param  int  $amount  What it moved, in minor units.
     * @param  ?int  $personKey  The row key of the person it is of; null for none.
     * @param  ?string  $paymentPlugin  The payment plugin's name the money went through; null for none.
     * @param  AccountingPostingState  $state  Where it stands.
     * @param  int  $tries  How many times it was tried.
     * @param  ?\DateTimeImmutable  $nextTryAt  When the job tries it again, for one that failed.
     * @param  ?RefusalCode  $lastFaultCode  The code of its last refusal; null for a code the catalogue does not hold.
     * @param  ?string  $lastFaultWords  Its last refusal, in the books' words.
     * @param  ?string  $externalType  The books' type of what it made.
     * @param  ?string  $externalId  The books' id of it.
     * @param  ?string  $externalLink  Where a person opens it in the books.
     * @param  ?string  $docNumber  The short key it carries.
     * @param  string  $requestId  The request id of its present attempt.
     * @param  ?\DateTimeImmutable  $postedAt  When it was posted.
     * @param  \DateTimeImmutable  $createdAt  When it was first tried.
     * @param  \DateTimeImmutable  $updatedAt  When it last changed.
     */
    public function __construct(
        public int $key,
        public string $publicId,
        public int $pluginKey,
        public AccountingRecordType $recordType,
        public string $recordId,
        public string $day,
        public string $currency,
        public int $amount,
        public ?int $personKey,
        public ?string $paymentPlugin,
        public AccountingPostingState $state,
        public int $tries,
        public ?\DateTimeImmutable $nextTryAt,
        public ?RefusalCode $lastFaultCode,
        public ?string $lastFaultWords,
        public ?string $externalType,
        public ?string $externalId,
        public ?string $externalLink,
        public ?string $docNumber,
        public string $requestId,
        public ?\DateTimeImmutable $postedAt,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $updatedAt,
    ) {}

    /**
     * A row as the database gave it.
     *
     * @param  \stdClass  $row  The row.
     */
    public static function of(\stdClass $row): self
    {
        $moment = static fn (mixed $value): ?\DateTimeImmutable => $value === null ? null : new \DateTimeImmutable((string) $value);

        return new self(
            (int) $row->id,
            (string) $row->public_id,
            (int) $row->plugin_id,
            AccountingRecordType::from((string) $row->record_type),
            (string) $row->record_id,
            (string) $row->day,
            (string) $row->currency,
            (int) $row->amount,
            $row->person_id === null ? null : (int) $row->person_id,
            $row->payment_plugin === null ? null : (string) $row->payment_plugin,
            AccountingPostingState::from((string) $row->state),
            (int) $row->tries,
            $moment($row->next_try_at),
            $row->last_fault_code === null ? null : RefusalCode::tryFrom((string) $row->last_fault_code),
            $row->last_fault_words === null ? null : (string) $row->last_fault_words,
            $row->external_type === null ? null : (string) $row->external_type,
            $row->external_id === null ? null : (string) $row->external_id,
            $row->external_link === null ? null : (string) $row->external_link,
            $row->doc_number === null ? null : (string) $row->doc_number,
            (string) $row->request_id,
            $moment($row->posted_at),
            new \DateTimeImmutable((string) $row->created_at),
            new \DateTimeImmutable((string) $row->updated_at),
        );
    }
}
