<?php

declare(strict_types=1);

namespace App\Models\Announcements;

use App\Contracts\AuditedRecord;
use App\Contracts\Referable;
use App\Enums\Announcements\AnnouncementStatus;
use App\Enums\Announcements\AnnouncementWebsiteVisibility;
use App\Enums\AuditClass;
use App\Models\Broadcasts\Broadcast;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Announcements\AnnouncementRepository;
use App\Support\Audit\AuditReference;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An announcement (docs/design.md MSG-12): a title and a body shown on the homes from its start to its end,
 * who sees it on the website, who posted it, and the one broadcast that sent it to its other places at its
 * start, where any was ticked. When it was posted is when it was made. Retired, it ends at once and stays on
 * record with its broadcast. Whether it is scheduled, current or ended is {@see status()}, never kept. Made,
 * changed and retired only through {@see AnnouncementRepository}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $title
 * @property string $body The admin's text with the documents' marks.
 * @property CarbonImmutable $starts_at When it is first shown, and its broadcast sent.
 * @property CarbonImmutable $ends_at When it is no longer shown; always after its start.
 * @property AnnouncementWebsiteVisibility $website_visibility
 * @property ?int $posted_by_person_id Who posted it; null for a caller who is no person.
 * @property ?int $posted_by_integration_key_id The integration key that posted it, where a key called alone; null otherwise.
 * @property ?int $broadcast_id The broadcast that sent it beyond the homes; null where nothing was sent.
 * @property ?CarbonImmutable $retired_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('announcements')]
#[Fillable(['title', 'body', 'starts_at', 'ends_at', 'website_visibility', 'posted_by_person_id', 'posted_by_integration_key_id', 'broadcast_id', 'retired_at'])]
final class Announcement extends Model implements AuditedRecord, Referable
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
            'starts_at' => AuditClass::Ordinary,
            'ends_at' => AuditClass::Ordinary,
            'website_visibility' => AuditClass::Ordinary,
            'posted_by_person_id' => AuditClass::Ordinary,
            'posted_by_integration_key_id' => AuditClass::Ordinary,
            'broadcast_id' => AuditClass::Ordinary,
            'retired_at' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * Where it stands at a moment: ended where it was retired or its end has come; else scheduled where its
     * start is to come; else current. The one rule, which {@see AnnouncementRepository::page()} keeps as query
     * conditions.
     *
     * @param  CarbonImmutable  $now  The time now.
     */
    public function status(CarbonImmutable $now): AnnouncementStatus
    {
        return match (true) {
            $this->retired_at !== null || $this->ends_at->lessThanOrEqualTo($now) => AnnouncementStatus::Ended,
            $now->lessThan($this->starts_at) => AnnouncementStatus::Scheduled,
            default => AnnouncementStatus::Current,
        };
    }

    /**
     * The pinned destinations it was posted to, each kept from its start to its end (MSG-12).
     *
     * @return HasMany<AnnouncementPin, $this>
     */
    public function pinnedDestinations(): HasMany
    {
        return $this->hasMany(AnnouncementPin::class);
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
            'broadcast_id' => AuditReference::toRecord(Broadcast::class),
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
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'website_visibility' => AnnouncementWebsiteVisibility::class,
            'posted_by_person_id' => 'integer',
            'posted_by_integration_key_id' => 'integer',
            'broadcast_id' => 'integer',
            'retired_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * The record's public id, as a reference names it.
     */
    #[\Override]
    public function referenceId(): PublicId
    {
        return $this->publicId();
    }

    /**
     * The name a reference gives it: its title.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->title;
    }
}
