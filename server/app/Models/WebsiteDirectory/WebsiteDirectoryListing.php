<?php

declare(strict_types=1);

namespace App\Models\WebsiteDirectory;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\WebsiteDirectory\WebsiteDirectoryListings;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A person's choices for the website directory (docs/design.md DIR-1): whether they are listed, and
 * whether their photo and their certifications are shown. Which of their own
 * fields are shown is kept on each value. A person with no row has chosen nothing, and is not listed.
 * Whether the listing shows now is derived when asked, from these choices and the person's standing
 * (DIR-4), never stored. Written only through {@see WebsiteDirectoryListings}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id Whose choices they are.
 * @property bool $listed
 * @property bool $show_photo
 * @property bool $show_certifications Kept for the certifications a later phase shows; nothing reads it yet.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('website_directory_listings')]
#[Fillable(['person_id', 'listed', 'show_photo', 'show_certifications'])]
final class WebsiteDirectoryListing extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: choices, none of them a value of the person's.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'listed' => AuditClass::Ordinary,
            'show_photo' => AuditClass::Ordinary,
            'show_certifications' => AuditClass::Ordinary,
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
        return ['person_id' => AuditReference::toRecord(Person::class)];
    }

    /**
     * The trail names a listing in the website directory through its person (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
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
            'listed' => 'boolean',
            'show_photo' => 'boolean',
            'show_certifications' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
