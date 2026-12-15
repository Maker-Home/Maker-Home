<?php

declare(strict_types=1);

namespace App\Models\InstructorPay;

use App\Contracts\AuditedRecord;
use App\Enums\AuditAction;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\InstructorPay\PayAtSubmission;
use App\Support\Audit\AuditPathViolation;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The percent of one instructor of a class in force when its attendance was submitted (docs/design.md
 * INS-3, INS-4), stored or an equal part. Written by {@see PayAtSubmission}, one for each person who
 * taught the class then, in the class's order, and kept as written (P7). Where the class kept none set, the
 * one set it is given afterwards may put the percents it states in place of the equal parts, once
 * ({@see replaceOnce()}). A merge moves it to the person kept and changes nothing else, so two shares of one
 * person of a class are read as one, added together.
 *
 * Its public id is for the audit trail alone.
 *
 * @property int $id
 * @property string $public_id
 * @property int $session_id
 * @property int $person_id The instructor.
 * @property int $percent A whole percent, 0 to 100.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('session_submitted_pay_shares')]
#[Fillable(['session_id', 'person_id', 'percent'])]
final class SubmittedPayShare extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;

    /** Whether the one write of the percent stated by the one set is saving. */
    private bool $replacingOnce = false;

    /**
     * Put the percent the one set of a class kept with none set states in place of the equal part kept,
     * through the audit path: the one change of its percent it is ever given. Its caller holds the class's
     * lock and gives it only while the class's terms are written once.
     *
     * @param  int  $percent  The whole percent stated, 0 to 100.
     */
    public function replaceOnce(int $percent): void
    {
        $this->percent = $percent;
        $this->replacingOnce = true;
        try {
            $this->save();
        } finally {
            $this->replacingOnce = false;
        }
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
        foreach (['public_id', 'session_id', 'person_id', 'percent', 'created_at', 'updated_at'] as $column) {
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
            'session_id' => AuditReference::toRecord(Session::class),
            'person_id' => AuditReference::toRecord(Person::class),
        ];
    }

    /**
     * The columns that name a person, which a merge moves (MEM-14).
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return ['person_id'];
    }

    /**
     * Refuse an update, but for a merge's move of the person it names and for the one write of its
     * percent, each changing that column alone, through the audit path.
     *
     * @param  Builder<static>  $query  The model's query.
     *
     * @throws AuditPathViolation When the update is anything else.
     */
    #[\Override]
    protected function performUpdate(Builder $query): bool
    {
        $changed = array_values(array_diff(array_keys($this->getDirty()), [$this->getUpdatedAtColumn()]));
        $allowed = $this->replacingOnce ? ['percent'] : ($this->movingPersonColumn === null ? null : [$this->movingPersonColumn]);
        if ($allowed === null || array_diff($changed, $allowed) !== []) {
            throw new AuditPathViolation('A share a class kept is never changed, but for a merge moving its person and the one set stating its percent (P7).');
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
        return [
            'session_id' => 'integer',
            'person_id' => 'integer',
            'percent' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
