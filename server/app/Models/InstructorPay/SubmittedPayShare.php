<?php

declare(strict_types=1);

namespace App\Models\InstructorPay;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\InstructorPay\PayAtSubmission;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The percent of one instructor of a class in force when its attendance was submitted (docs/design.md
 * INS-3, INS-4), stored or an equal part. Written once by {@see PayAtSubmission}, one for each person who
 * taught the class then, in the class's order, and kept as written (P7). A merge moves it to the person
 * kept and changes nothing else, so two shares of one person of a class are read as one, added together.
 *
 * Its public id is for the audit trail alone.
 *
 * @property int $id
 * @property string $public_id
 * @property int $event_id
 * @property int $person_id The instructor.
 * @property int $percent A whole percent, 0 to 100.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('event_submitted_pay_shares')]
#[Fillable(['event_id', 'person_id', 'percent'])]
final class SubmittedPayShare extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;

    /**
     * Each column's audit class: nothing here is a secret or a contact detail.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'event_id', 'person_id', 'percent', 'created_at', 'updated_at'] as $column) {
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
            'event_id' => AuditReference::toRecord(Event::class),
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
     * The columns' PHP types.
     *
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'event_id' => 'integer',
            'person_id' => 'integer',
            'percent' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
