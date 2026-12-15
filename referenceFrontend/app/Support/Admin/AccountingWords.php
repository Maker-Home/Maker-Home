<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\AccountingPayeeLine;
use App\ApiClient\AccountingPayeeType;
use App\ApiClient\AccountingPosting;
use App\ApiClient\AccountingPostingState;
use App\ApiClient\AccountingRecordType;
use App\Enums\Tone;

/**
 * The words of the books (docs/design.md PAY-15, QBO-3, QBO-4, QBO-5, QBO-6): where a record's posting stands,
 * the type of record it posts, the one line a record's page says of it, the customer or vendor it posts to,
 * and the page of the record it posts where the admin screens have one. A value a newer server sends that this frontend does not know is read as its
 * key in words ({@see Words::of()}).
 */
final class AccountingWords
{
    /** The operation that lists the postings, whose permission every view of them asks. */
    public const string LIST = 'listAccountingPostings';

    /** The operation behind Retry and Post again. */
    public const string RETRY = 'retryAccountingPosting';

    /** The operation behind Post again. */
    public const string REPOST = 'repostAccountingPosting';

    /**
     * Where a posting stands, in a word or two.
     *
     * @param  AccountingPostingState|string  $state  The posting's state.
     */
    public static function state(AccountingPostingState|string $state): string
    {
        return match ($state) {
            AccountingPostingState::Waiting => 'Waiting',
            AccountingPostingState::Posted => 'Posted',
            AccountingPostingState::Failed => 'Failed',
            AccountingPostingState::NeedsPerson => 'Waits for a person',
            AccountingPostingState::DeletedThere => 'Deleted in the books',
            AccountingPostingState::SwitchOff => 'Held: switch off',
            default => Words::of($state),
        };
    }

    /**
     * The tone of a posting's status: success once posted, danger where it failed or was deleted there,
     * warning where it waits for a person, info where it is held because its payment company's switch "Post
     * its sales and refunds" is off (posted if the switch comes back on), neutral while it waits for the job.
     *
     * @param  AccountingPostingState|string  $state  The posting's state.
     */
    public static function tone(AccountingPostingState|string $state): Tone
    {
        return match ($state) {
            AccountingPostingState::Posted => Tone::Success,
            AccountingPostingState::Failed, AccountingPostingState::DeletedThere => Tone::Danger,
            AccountingPostingState::NeedsPerson => Tone::Warning,
            AccountingPostingState::SwitchOff => Tone::Info,
            default => Tone::Neutral,
        };
    }

    /**
     * The type of record a posting posts.
     *
     * @param  AccountingRecordType|string  $type  The record's type.
     */
    public static function recordType(AccountingRecordType|string $type): string
    {
        return match ($type) {
            AccountingRecordType::Payment => 'Payment',
            AccountingRecordType::Refund => 'Refund',
            AccountingRecordType::CreditMove => 'Credit',
            AccountingRecordType::ExternalSale => 'Sale at a register',
            AccountingRecordType::ExternalSaleRefund => 'Refund at a register',
            AccountingRecordType::PersonPayment => 'Person payment',
            AccountingRecordType::PersonPaymentVoid => 'Person payment voided',
            AccountingRecordType::ReimbursementCredit => 'Reimbursement as credit',
            AccountingRecordType::ReimbursementCreditVoid => 'Reimbursement as credit voided',
            AccountingRecordType::Payout => 'Payout',
            default => Words::of($type),
        };
    }

    /**
     * The choices of the list's filter of states, by the value the API takes.
     *
     * @return array<string, string>
     */
    public static function states(): array
    {
        $choices = [];
        foreach (AccountingPostingState::cases() as $state) {
            $choices[$state->value] = self::state($state);
        }

        return $choices;
    }

    /**
     * The choices of the list's filter of record types, by the value the API takes.
     *
     * @return array<string, string>
     */
    public static function recordTypes(): array
    {
        $choices = [];
        foreach (AccountingRecordType::cases() as $type) {
            $choices[$type->value] = self::recordType($type);
        }

        return $choices;
    }

    /**
     * The one line a record's page says of its posting, after "Books:": Posted, Waiting, or the state with
     * the books' own words where it was refused.
     *
     * @param  AccountingPosting  $posting  The posting.
     */
    public static function line(AccountingPosting $posting): string
    {
        $words = $posting->lastFaultWords;

        return match ($posting->state) {
            AccountingPostingState::Failed, AccountingPostingState::NeedsPerson, AccountingPostingState::DeletedThere => self::state($posting->state).($words !== null && $words !== '' ? ': '.$words : ''),
            default => self::state($posting->state),
        };
    }

    /**
     * Whether Retry is offered for a posting: one that failed or waits for a person.
     *
     * @param  AccountingPosting  $posting  The posting.
     */
    public static function retryable(AccountingPosting $posting): bool
    {
        return in_array($posting->state, [AccountingPostingState::Failed, AccountingPostingState::NeedsPerson], true);
    }

    /**
     * The customer or vendor a posting posts to, as its row says it: the plugin's own name, the type and the
     * books' id, "QuickBooks customer 58".
     *
     * @param  AccountingPayeeLine  $payee  The customer or vendor.
     */
    public static function payee(AccountingPayeeLine $payee): string
    {
        return trim($payee->plugin.' '.self::payeeType($payee->type).' '.$payee->reference);
    }

    /**
     * A type of payee in words, in lower case, to stand inside a line: "customer", "vendor".
     *
     * @param  AccountingPayeeType|string  $type  The type.
     */
    public static function payeeType(AccountingPayeeType|string $type): string
    {
        return match ($type) {
            AccountingPayeeType::Customer => 'customer',
            AccountingPayeeType::Vendor => 'vendor',
            default => strtolower(Words::of($type)),
        };
    }

    /**
     * Whether a posting offers the pick of its person's customer or vendor (QBO-4, W-150): one that waits for a
     * person, of a person who has none of the type it posts to.
     *
     * @param  AccountingPosting  $posting  The posting.
     */
    public static function payeePickable(AccountingPosting $posting): bool
    {
        return $posting->state === AccountingPostingState::NeedsPerson && $posting->person !== null && $posting->payee === null && $posting->payeeType instanceof AccountingPayeeType;
    }

    /**
     * Whether Post again is offered for a posting: one whose object was deleted in the books.
     *
     * @param  AccountingPosting  $posting  The posting.
     */
    public static function repostable(AccountingPosting $posting): bool
    {
        return $posting->state === AccountingPostingState::DeletedThere;
    }

    /**
     * The page of the record a posting posts, where the admin screens have one, as its route's name and
     * parameters: a payment's and an person payment's; null for any other, a refund among them, which
     * stands on its payment's page.
     *
     * @param  AccountingPosting  $posting  The posting.
     * @return ?array{0: string, 1: array<string, string>}
     */
    public static function recordPage(AccountingPosting $posting): ?array
    {
        return match ($posting->recordType) {
            AccountingRecordType::Payment => ['admin.payments.show', ['paymentId' => $posting->recordId]],
            AccountingRecordType::PersonPayment => ['admin.instructorPay.payments.show', ['personPaymentId' => $posting->recordId]],
            default => null,
        };
    }
}
