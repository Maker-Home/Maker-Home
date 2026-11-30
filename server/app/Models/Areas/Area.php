<?php

declare(strict_types=1);

namespace App\Models\Areas;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\LimitedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasOutOfServiceMark;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\UnderAreaLimit;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Areas\Areas;
use App\Support\Areas\AreaChain;
use App\Support\Audit\AuditReference;
use App\Support\People\PostalAddress;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An area (docs/design.md ACC-29, ACC-12, D284, D285): a place that access is controlled to, such as a
 * site, a building, a shop or a room, by the name an admin typed. It sits inside one other area or inside
 * none, and one inside none is a building or a site. Areas nest four levels deep at most, and never in a
 * loop. It can have an address of its own, and it can be marked out of service. Hardware is located at
 * it, and tools belong to it. A holding limited to it reaches it and every area inside it, with their
 * tools and hardware. It is retired and never deleted, since the access record names it. Written only
 * through {@see Areas}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name What the organization calls it, 1 to 100 characters.
 * @property ?int $parent_id The area it sits inside; null at the top.
 * @property ?string $address_line_1 The first line of its own address; null where it has none.
 * @property ?string $address_line_2
 * @property ?string $address_line_3
 * @property ?string $address_city
 * @property ?string $address_region
 * @property ?string $address_postal_code
 * @property ?string $address_country An ISO 3166 two-letter country code.
 * @property ?CarbonImmutable $retired_at When it was retired; null while it is not.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read ?Area $parent
 */
#[Table('areas')]
#[Fillable(['name', 'parent_id', 'address_line_1', 'address_line_2', 'address_line_3', 'address_city', 'address_region', 'address_postal_code', 'address_country', 'out_of_service_reason', 'out_of_service_since', 'out_of_service_by_person_id', 'out_of_service_by_integration_key_id', 'retired_at'])]
final class Area extends Model implements AuditedRecord, LimitedRecord, Referable
{
    use Audited;
    use HasOutOfServiceMark;
    use HasPublicId;
    use UnderAreaLimit;
    use WritesMoments;

    /** The most levels areas nest: a site, a building on it, a shop in the building, a room in the shop. */
    public const int MOST_LEVELS = 4;

    /**
     * Each column's audit class: nothing of an area is secret or a person's, and the person who marked it
     * is named by their row alone.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'parent_id' => AuditClass::Ordinary,
            'address_line_1' => AuditClass::Ordinary,
            'address_line_2' => AuditClass::Ordinary,
            'address_line_3' => AuditClass::Ordinary,
            'address_city' => AuditClass::Ordinary,
            'address_region' => AuditClass::Ordinary,
            'address_postal_code' => AuditClass::Ordinary,
            'address_country' => AuditClass::Ordinary,
            'out_of_service_reason' => AuditClass::Ordinary,
            'out_of_service_since' => AuditClass::Ordinary,
            'out_of_service_by_person_id' => AuditClass::Ordinary,
            'out_of_service_by_integration_key_id' => AuditClass::Ordinary,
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
            'parent_id' => AuditReference::toRecord(self::class),
            'out_of_service_by_person_id' => AuditReference::toRecord(Person::class),
            'out_of_service_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * Every area above any of some areas, read in one statement however deep they sit, so a page of
     * areas costs the same at one level as at four.
     *
     * @param  list<Area>  $areas  The areas, saved.
     * @return array<int, Area> Each area above one of them, by row key; none for areas at the top.
     */
    public static function above(array $areas): array
    {
        $keys = array_values(array_unique(array_map(static fn (Area $area): int => $area->id, $areas)));
        if ($keys === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($keys), '?'));
        $found = [];
        $rows = self::query()->whereRaw(
            "areas.id IN (WITH RECURSIVE up(id) AS (SELECT parent_id FROM areas WHERE id IN ({$marks}) AND parent_id IS NOT NULL UNION SELECT a.parent_id FROM areas a JOIN up ON a.id = up.id WHERE a.parent_id IS NOT NULL) SELECT id FROM up)",
            $keys,
        )->get();
        foreach ($rows as $area) {
            $found[$area->id] = $area;
        }

        return $found;
    }

    /**
     * Its chain, itself and every area above it, read now in one statement.
     */
    public function chain(): AreaChain
    {
        return AreaChain::of($this, self::above([$this]));
    }

    /**
     * The area it sits inside.
     *
     * @return BelongsTo<Area, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * Its own address; null where it has none, when it takes the address of the nearest area above that
     * has one.
     */
    public function ownAddress(): ?PostalAddress
    {
        if ($this->address_line_1 === null) {
            return null;
        }
        $lines = array_values(array_filter([$this->address_line_1, $this->address_line_2, $this->address_line_3], static fn (?string $line): bool => $line !== null));

        return new PostalAddress($lines, (string) $this->address_city, (string) $this->address_region, (string) $this->address_postal_code, (string) $this->address_country);
    }

    /**
     * Give it an address of its own, or clear it, so it takes the address of the area above.
     *
     * @param  ?PostalAddress  $address  The address; null for none.
     */
    public function setOwnAddress(?PostalAddress $address): void
    {
        $this->address_line_1 = $address?->lines[0];
        $this->address_line_2 = $address?->lines[1] ?? null;
        $this->address_line_3 = $address?->lines[2] ?? null;
        $this->address_city = $address?->city;
        $this->address_region = $address?->region;
        $this->address_postal_code = $address?->postalCode;
        $this->address_country = $address?->country;
    }

    /**
     * An area is the first of its own chain.
     */
    #[\Override]
    public function limitArea(): self
    {
        return $this;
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
            'parent_id' => 'integer',
            'out_of_service_by_person_id' => 'integer',
            'out_of_service_by_integration_key_id' => 'integer',
            'out_of_service_since' => 'immutable_datetime',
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
     * The name a reference gives it.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->name;
    }
}
