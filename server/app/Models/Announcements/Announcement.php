<?php

declare(strict_types=1);

namespace App\Models\Announcements;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Blasts\Blast;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Announcements\AnnouncementBook;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An announcement (docs/design.md MSG-12): a title and a body shown on the homes until it is retired, whether
 * the website shows it too, who posted it, and the one blast that sent it to its other places, where any was
 * ticked. When it was posted is when it was made. Retired, it stays on record with its blast. Made, changed
 * and retired only through {@see AnnouncementBook}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $title
 * @property string $body The admin's text with the documents' marks.
 * @property bool $on_website
 * @property ?int $posted_by_person_id Who posted it; null for a caller who is no person.
 * @property ?int $posted_by_integration_key_id The integration key that posted it, where a key called alone; null otherwise.
 * @property ?int $blast_id The blast that sent it beyond the homes; null where nothing was sent.
 * @property ?CarbonImmutable $retired_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('announcements')]
#[Fillable(['title', 'body', 'on_website', 'posted_by_person_id', 'posted_by_integration_key_id', 'blast_id', 'retired_at'])]
final class Announcement extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the words are an admin's, and nothing of it is a person's field.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'title' => AuditClass::Ordinary,
            'body' => AuditClass::Ordinary,
            'on_website' => AuditClass::Ordinary,
            'posted_by_person_id' => AuditClass::Ordinary,
            'posted_by_integration_key_id' => AuditClass::Ordinary,
            'blast_id' => AuditClass::Ordinary,
            'retired_at' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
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
            'posted_by_person_id' => AuditReference::toRecord(Person::class),
            'posted_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'blast_id' => AuditReference::toRecord(Blast::class),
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
            'on_website' => 'boolean',
            'posted_by_person_id' => 'integer',
            'posted_by_integration_key_id' => 'integer',
            'blast_id' => 'integer',
            'retired_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
