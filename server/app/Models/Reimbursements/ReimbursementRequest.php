<?php

declare(strict_types=1);

namespace App\Models\Reimbursements;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Reimbursements\ReimbursementMethod;
use App\Enums\Reimbursements\ReimbursementRequestEnd;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\InstructorPay\PersonEarning;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Ledger\Credit;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\Sessions\Session;
use App\Services\Reimbursements\ReimbursementRequests;
use App\Support\Audit\AuditReference;
use App\Support\Memberships\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A reimbursement request (docs/design.md PAY-74 to PAY-77): a person asks to be paid back for something they
 * bought for the organization, with the amount, what it was for, the way they ask for it, paid out or credit,
 * the receipt ({@see ReimbursementReceipt}) and, where asked on a class they are named on, the class; and how it
 * ended once, when, by whom, the treasurer's reason, the amount approved and the line owed or the credit the
 * approval wrote, which says the way it was approved. Where it stands is worked out from how it ended and from
 * whether a negating line voids its line or a void takes its credit back, never stored apart (P6). Written only
 * through {@see ReimbursementRequests}.
 *
 * It belongs to the person who asked, whose relationship to a caller the permission function reads (PRM-15).
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id The person who asked.
 * @property ?int $session_id The class it was asked on; null for one asked from Billing.
 * @property int $amount What was asked, in minor units, above nothing.
 * @property string $currency
 * @property string $description What it was for, as typed.
 * @property ReimbursementMethod $method The way its person asked to be paid back.
 * @property ?CarbonImmutable $ended_at When it ended; null while it waits.
 * @property ?ReimbursementRequestEnd $ended_as How it ended; null while it waits.
 * @property ?int $ended_by_person_id Who ended it; null while it waits, or for one a key ended.
 * @property ?int $ended_by_integration_key_id The integration key that ended it, where a key called alone; null otherwise.
 * @property ?string $expense_account_reference The books' id of the receipt's expense account its approval named (PAY-76); null where none was named.
 * @property ?string $expense_account_name That account's name, as the books showed it at the approval; null where none was named.
 * @property ?string $end_reason Why the treasurer declined it, or approved an amount other than was asked; null otherwise.
 * @property ?int $approved_amount What was approved, in minor units; null but for an approval.
 * @property ?int $earning_id The line owed the approval wrote, for one approved paid out; null otherwise.
 * @property ?int $credit_id The credit the approval wrote, for one approved as credit; null otherwise.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('reimbursement_requests')]
#[Fillable(['person_id', 'session_id', 'amount', 'currency', 'description', 'method', 'ended_at', 'ended_as', 'ended_by_person_id', 'ended_by_integration_key_id', 'end_reason', 'approved_amount', 'earning_id', 'credit_id', 'expense_account_reference', 'expense_account_name'])]
final class ReimbursementRequest extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The columns that name a person, which a merge moves. */
    public const array PERSON_COLUMNS = ['person_id', 'ended_by_person_id'];

    /**
     * What was asked.
     */
    public function money(): Money
    {
        return new Money($this->amount, $this->currency);
    }

    /**
     * What was approved; null but for an approval.
     */
    public function approvedMoney(): ?Money
    {
        return $this->approved_amount === null ? null : new Money($this->approved_amount, $this->currency);
    }

    /**
     * The way it was approved, worked out from what the approval wrote; null but for an approval.
     */
    public function approvedMethod(): ?ReimbursementMethod
    {
        return match (true) {
            $this->credit_id !== null => ReimbursementMethod::Credit,
            $this->earning_id !== null => ReimbursementMethod::PaidOut,
            default => null,
        };
    }

    /**
     * Each column's audit class: nothing here is a secret or a contact detail.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'person_id', 'session_id', 'amount', 'currency', 'description', 'method', 'ended_at', 'ended_as', 'ended_by_person_id', 'ended_by_integration_key_id', 'end_reason', 'approved_amount', 'earning_id', 'credit_id', 'expense_account_reference', 'expense_account_name', 'created_at', 'updated_at'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }

        return $classes;
    }

    /**
     * What each reference column refers to.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'person_id' => AuditReference::toOwner(Person::class),
            'session_id' => AuditReference::toRecord(Session::class),
            'ended_by_person_id' => AuditReference::toRecord(Person::class),
            'ended_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'earning_id' => AuditReference::toRecord(PersonEarning::class),
            'credit_id' => AuditReference::toRecord(Credit::class),
        ];
    }

    /**
     * The person it belongs to: the person who asked.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
    }

    /**
     * Move a column that names the person a merge merges away to the person it keeps (MEM-14), through the
     * audit path.
     *
     * @param  string  $column  One of {@see self::PERSON_COLUMNS}.
     * @param  int  $from  The person merged away.
     * @param  int  $to  The person kept.
     *
     * @throws \LogicException When the column names no person, or not the person merged away.
     */
    public function movePerson(string $column, int $from, int $to): void
    {
        if (! in_array($column, self::PERSON_COLUMNS, true) || $this->getAttribute($column) !== $from) {
            throw new \LogicException("The column {$column} of a reimbursement request does not name the person merged away.");
        }
        $this->setAttribute($column, $to);
        $this->save();
    }

    /**
     * The columns' PHP types.
     *
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'person_id' => 'integer',
            'session_id' => 'integer',
            'amount' => 'integer',
            'ended_at' => 'immutable_datetime',
            'ended_as' => ReimbursementRequestEnd::class,
            'ended_by_person_id' => 'integer',
            'ended_by_integration_key_id' => 'integer',
            'approved_amount' => 'integer',
            'earning_id' => 'integer',
            'credit_id' => 'integer',
            'method' => ReimbursementMethod::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
