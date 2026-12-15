<?php

declare(strict_types=1);

namespace App\Models\InstructorPay;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\InstructorPay\PayArrangements;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The percent of one instructor of a class (docs/design.md INS-3): what part of the pay that belongs to the
 * class as a whole is theirs. A class's shares are stored together, naming exactly the people who taught
 * it then and totaling 100, and are written through {@see PayArrangements}. They are in force only while
 * they still name exactly the people who teach the class.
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
#[Table('session_pay_shares')]
#[Fillable(['session_id', 'person_id', 'percent'])]
final class SessionPayShare extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;

    /** The columns that name a person, which a merge moves. */
    public const array PERSON_COLUMNS = ['person_id'];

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
