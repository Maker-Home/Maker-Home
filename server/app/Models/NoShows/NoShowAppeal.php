<?php

declare(strict_types=1);

namespace App\Models\NoShows;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\Registrations\Registration;
use App\Services\NoShows\NoShowAppeals;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An appeal of a no-show (docs/design.md EVT-22): the registration that is the no-show, one appeal for
 * each, the person's words, and for one an admin declined, when, by whom and why. Whether it waits, was
 * granted or was withdrawn is worked out and never stored ({@see NoShowAppeals}). It is the record of the
 * registration's person, so a path that names it is answered only to a caller who may see that person
 * (SEC-10).
 *
 * @property int $id
 * @property string $public_id
 * @property int $registration_id The no-show appealed.
 * @property string $reason Why, in the person's words.
 * @property ?CarbonImmutable $declined_at When an admin declined it; null for one not declined.
 * @property ?int $declined_by_person_id Who declined it; null for one not declined.
 * @property ?int $declined_by_integration_key_id The integration key that declined it, where a key called alone; null otherwise.
 * @property ?string $decline_reason Why it was declined, in the admin's words; null for one not declined.
 * @property CarbonImmutable $created_at When it was made.
 * @property CarbonImmutable $updated_at
 * @property-read Registration $registration
 */
#[Table('no_show_appeals')]
#[Fillable(['registration_id', 'reason', 'declined_at', 'declined_by_person_id', 'declined_by_integration_key_id', 'decline_reason'])]
final class NoShowAppeal extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The columns that name a person, which a merge moves. */
    public const array PERSON_COLUMNS = ['declined_by_person_id'];

    /**
     * Each column's audit class. The person's words and the admin's may say something personal, so each is
     * sensitive (AUD-9).
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'registration_id', 'declined_at', 'declined_by_person_id', 'declined_by_integration_key_id'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }
        $classes['reason'] = AuditClass::Sensitive;
        $classes['decline_reason'] = AuditClass::Sensitive;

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
            'registration_id' => AuditReference::toRecord(Registration::class),
            'declined_by_person_id' => AuditReference::toRecord(Person::class),
            'declined_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names an appeal of a no-show through its registration (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'registration_id';
    }

    /**
     * The person of the registration appealed.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->loadMissing('registration')->registration->person_id;
    }

    /**
     * The registration that is the no-show appealed.
     *
     * @return BelongsTo<Registration, $this>
     */
    public function registration(): BelongsTo
    {
        return $this->belongsTo(Registration::class, 'registration_id');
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
            throw new \LogicException("The column {$column} of an appeal of a no-show does not name the person merged away.");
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
            'registration_id' => 'integer',
            'declined_at' => 'immutable_datetime',
            'declined_by_person_id' => 'integer',
            'declined_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
