<?php

declare(strict_types=1);

namespace App\Models\CalendarFeeds;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\CalendarFeeds\CalendarFeeds;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A person's private calendar feed (docs/design.md EVT-14, API-23): that the person has a feed address,
 * and when it was made. The address holds a secret, of which the row keeps the fingerprint alone, and the
 * person has one address at most. A new address replaces the row whole. Written only through
 * {@see CalendarFeeds}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id Whose feed it is.
 * @property string $fingerprint The SHA-256 of the address's secret, in hexadecimal.
 * @property CarbonImmutable $created_at When the address was made.
 * @property CarbonImmutable $updated_at
 */
#[Table('calendar_feeds')]
#[Fillable(['person_id', 'fingerprint'])]
final class CalendarFeed extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the fingerprint is a secret's, so the audit trail never holds it.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'fingerprint' => AuditClass::Secret,
        ];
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
            'person_id' => AuditReference::toRecord(Person::class),
        ];
    }

    /**
     * The trail names a calendar feed through its person (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
    }

    /**
     * The row key of the person it belongs to.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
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
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
