<?php

declare(strict_types=1);

namespace App\Models\InstructorPay;

use App\Contracts\AuditedRecord;
use App\Enums\AuditAction;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Services\InstructorPay\InstructorEarningQuestions;
use App\Support\Audit\AuditPathViolation;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * An instructor's question on a line of what they earned (docs/design.md INS-7, P7): their note and, once
 * the treasurer answers it, the answer, when, and who answered, a person or an integration key. A line has
 * at most one question without an answer; once it is answered the line may be questioned again. Written
 * once and changed once, when it is answered ({@see answerOnce()}); never removed. A merge moves the people
 * it names. Written only through {@see InstructorEarningQuestions}.
 *
 * Its public id is for the audit trail alone.
 *
 * @property int $id
 * @property string $public_id
 * @property int $instructor_earning_id
 * @property string $note What the instructor asked, in their words.
 * @property int $asked_by_person_id The instructor who asked it.
 * @property ?string $answer The treasurer's answer; null until it is answered.
 * @property ?int $answered_by_person_id The person who answered it; null until then, and where a key did.
 * @property ?int $answered_by_integration_key_id The integration key that answered it, where a key called alone; null otherwise.
 * @property ?CarbonImmutable $answered_at When it was answered; null until then.
 * @property CarbonImmutable $created_at When it was asked.
 * @property CarbonImmutable $updated_at
 */
#[Table('instructor_earning_questions')]
#[Fillable(['instructor_earning_id', 'note', 'asked_by_person_id'])]
final class InstructorEarningQuestion extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;

    /** The columns the one answer writes. */
    private const array ANSWER_COLUMNS = ['answer', 'answered_by_person_id', 'answered_by_integration_key_id', 'answered_at'];

    /** Whether the one write of the answer is saving. */
    private bool $answering = false;

    /**
     * Write the answer through the audit path: the one change a question is ever given, while it has none.
     * Its caller holds the question's row locked.
     *
     * @param  string  $answer  The answer.
     * @param  array<string, ?int>  $answeredBy  Who answered, as the pair of columns that keeps it.
     * @param  \DateTimeImmutable  $at  When.
     *
     * @throws AuditPathViolation When it was answered already.
     */
    public function answerOnce(string $answer, array $answeredBy, \DateTimeImmutable $at): void
    {
        $this->forceFill(['answer' => $answer, ...$answeredBy, 'answered_at' => $at]);
        $this->answering = true;
        try {
            $this->save();
        } finally {
            $this->answering = false;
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
        foreach (['public_id', 'instructor_earning_id', 'note', 'asked_by_person_id', ...self::ANSWER_COLUMNS, 'created_at', 'updated_at'] as $column) {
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
            'instructor_earning_id' => AuditReference::toRecord(InstructorEarning::class),
            'asked_by_person_id' => AuditReference::toRecord(Person::class),
            'answered_by_person_id' => AuditReference::toRecord(Person::class),
            'answered_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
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
        return ['asked_by_person_id', 'answered_by_person_id'];
    }

    /**
     * Refuse an update, but for a merge's move of a person it names and for the one write of its answer
     * while it has none, each changing those columns alone, through the audit path.
     *
     * @param  Builder<static>  $query  The model's query.
     *
     * @throws AuditPathViolation When the update is anything else.
     */
    #[\Override]
    protected function performUpdate(Builder $query): bool
    {
        $changed = array_values(array_diff(array_keys($this->getDirty()), [$this->getUpdatedAtColumn()]));
        $allowed = match (true) {
            $this->answering && $this->getOriginal('answered_at') === null => self::ANSWER_COLUMNS,
            $this->movingPersonColumn !== null => [$this->movingPersonColumn],
            default => null,
        };
        if ($allowed === null || array_diff($changed, $allowed) !== []) {
            throw new AuditPathViolation('A question on a line of earnings is never changed, but for its one answer and a merge moving a person it names (P7).');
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
            'instructor_earning_id' => 'integer',
            'asked_by_person_id' => 'integer',
            'answered_by_person_id' => 'integer',
            'answered_by_integration_key_id' => 'integer',
            'answered_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
