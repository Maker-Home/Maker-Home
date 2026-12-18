<?php

declare(strict_types=1);

namespace App\Models\InstructorPay;

use App\Contracts\AuditedRecord;
use App\Enums\AuditAction;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\Sessions\Session;
use App\Services\InstructorPay\PayAtSubmission;
use App\Support\Audit\AuditPathViolation;
use App\Support\Audit\AuditReference;
use App\Support\InstructorPay\PayTerms;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * How the instructors of one class were paid when its attendance was submitted (docs/design.md INS-3,
 * INS-4): the terms in force at that moment, none where none was set, whether they were its program's, and
 * whether its shares were equal parts. One for a class at most, written by {@see PayAtSubmission} and kept
 * as written (P7): the class answers it from then on, whatever its program or its instructors later say. One
 * kept with none set has its terms written once afterwards, by the one set such a class is given
 * ({@see fillOnce()}); from then on it too is never changed.
 *
 * Its public id is for the audit trail alone: the API names it by its class.
 *
 * @property int $id
 * @property string $public_id
 * @property int $session_id
 * @property bool $from_program Whether the terms were its program's.
 * @property bool $shares_equal Whether the shares were equal parts.
 * @property CarbonImmutable $created_at When the attendance was submitted.
 * @property CarbonImmutable $updated_at
 */
#[Table('session_submitted_pay_arrangements')]
#[Fillable(['session_id', 'type', 'amount', 'currency', 'hours', 'percent', 'materials_fee_counts', 'from_program', 'shares_equal'])]
final class SubmittedPayArrangement extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use KeepsPayTerms;

    /** Whether the one write of the terms of one kept with none set is saving. */
    private bool $fillingOnce = false;

    /**
     * Write the terms of one kept with none set, and whether its shares are equal parts, through the audit
     * path: the one change it is ever given.
     *
     * @param  PayTerms  $terms  The terms set.
     * @param  bool  $sharesEqual  Whether the shares kept with them are equal parts.
     *
     * @throws \LogicException When it was kept with terms, or has been given them already.
     */
    public function fillOnce(PayTerms $terms, bool $sharesEqual): void
    {
        if ($this->getOriginal('type') !== null) {
            throw new \LogicException('What a class kept with terms is never changed.');
        }
        $this->keep($terms);
        $this->shares_equal = $sharesEqual;
        $this->fillingOnce = true;
        try {
            $this->save();
        } finally {
            $this->fillingOnce = false;
        }
    }

    /**
     * The terms kept; null where none was set.
     */
    public function keptTerms(): ?PayTerms
    {
        return $this->getAttribute('type') === null ? null : $this->terms();
    }

    /**
     * Each column's audit class: nothing here is a secret or a contact detail.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return self::ordinary(['session_id', 'from_program', 'shares_equal']);
    }

    /**
     * What each reference column refers to.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['session_id' => AuditReference::toRecord(Session::class)];
    }

    /**
     * The trail names a submitted pay arrangement through its session (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'session_id';
    }

    /**
     * No column names a person.
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return [];
    }

    /**
     * Refuse an update, but for the one write of the terms of one kept with none set, which changes the
     * terms and whether the shares are equal and nothing else, through the audit path. No column names a
     * person, so a merge moves nothing here, and nothing else is ever changed.
     *
     * @param  Builder<static>  $query  The model's query.
     *
     * @throws AuditPathViolation When the update is anything else.
     */
    #[\Override]
    protected function performUpdate(Builder $query): bool
    {
        $changed = array_diff(array_keys($this->getDirty()), [...self::TERM_COLUMNS, 'shares_equal', $this->getUpdatedAtColumn()]);
        if (! $this->fillingOnce || $changed !== []) {
            throw new AuditPathViolation('What a class kept is never changed, but for its terms written once where it kept none set (P7).');
        }

        return $this->auditedConnection()->recordServices()->auditPath
            ->write($this, AuditAction::Updated, fn (): bool => parent::performUpdate($query));
    }

    /**
     * The columns' PHP types.
     *
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return ['session_id' => 'integer', 'from_program' => 'boolean', 'shares_equal' => 'boolean', ...self::termCasts()];
    }
}
