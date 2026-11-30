<?php

declare(strict_types=1);

namespace App\Models\Hardware;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\LimitedRecord;
use App\Contracts\Referable;
use App\Enums\Access\AccessCredentialType;
use App\Enums\AuditClass;
use App\Enums\Catalogue\HardwareType;
use App\Models\Areas\Area;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\UnderAreaLimit;
use App\Models\Events\Event;
use App\Models\HardwareReleases\HardwareRelease;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\Tools\Tool;
use App\Services\Hardware\HardwareService;
use App\Support\Audit\AuditReference;
use App\Support\Hardware\Demonstration;
use App\Support\Hardware\HardwareSettingValues;
use App\Support\Hardware\Screen;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A piece of hardware (docs/design.md D38, R586): what the organization attaches or places, of one type.
 * Added, changed and retired only through {@see HardwareService}.
 *
 * Its key is one fact about it: the keys tied to it name it, and the one that works is its key (HW-3).
 * What it is told to show while it waits is a layout's name and its values
 * ({@see Screen}), the values as a list of name and value in the order given, both null while nothing is
 * set. A demonstration it is in ({@see Demonstration}) is a name and an end, both null while it is in
 * none; one past its end is none, read from the clock, and the columns stay. Once retired it is kept on
 * record only.
 *
 * Its settings are kept on its record, every name its type states, checked against its type's list when
 * they are set (HW-17); none set reads each at the value it starts from.
 *
 * What it reads is a fact on its own record (ACC-24): the types of credential it reads, one or more, in the
 * order of their cases, which its type starts it from and an admin sets. A credential of another type
 * shown to it is nobody's.
 *
 * A check-in tablet is pointed at one event, by a person or an integration key, or at nothing (HW-11):
 * the pointing is the act and is kept, and whether it reaches the event now is read from the event's window
 * at each call and stored nowhere.
 *
 * It may be ordered to run a release of its type (HW-15): the release, when and by whom it was ordered, the
 * one higher version it goes back from, written when the order was made from the version it last stated,
 * and the text of the last fault it reported about the update. The order is kept after it ends, until the
 * next order or the release's deletion.
 *
 * It is located at one tool or one area, or nowhere (HW-5). The area it belongs to is worked out when
 * asked and kept nowhere (P6): the area it is located at, or its tool's area; none where it is located
 * nowhere. It is under the limits of that area and every area above it (ACC-29, D126, D284, D285).
 *
 * @property int $id
 * @property string $public_id
 * @property string $name What the admin called it.
 * @property string $type A key of the catalogue of hardware types.
 * @property ?int $added_by_person_id Who added it; null where nobody on record did.
 * @property ?int $added_by_integration_key_id The integration key that added it, where a key called alone; null otherwise.
 * @property ?string $screen_layout The layout it is told to show; null while nothing is set.
 * @property ?list<array{0: string, 1: string}> $screen_values Each value it is told to show, as its name and the value, in the order given; null while nothing is set.
 * @property ?string $demonstration_name What it plays in a demonstration; null while it is in none.
 * @property ?CarbonImmutable $demonstration_ends_at When that demonstration ends by itself; null while it is in none.
 * @property ?list<string> $credential_types The value of each type of credential it reads, one or more, in the order of their cases; null only on a piece read while the migration that adds it is pending.
 * @property ?array<string, int|string|null> $settings Its settings, every name its type states, by name (HW-17); null while none was ever set, when each is at the value it starts from.
 * @property ?int $pointed_event_id The event a check-in tablet was pointed at; null while it is pointed at nothing. What it reaches now is worked out from it and the event's window (HW-11).
 * @property ?CarbonImmutable $pointed_at When it was pointed there; null while it is pointed at nothing.
 * @property ?int $pointed_by_person_id Who pointed it there; null where an integration key did, or it is pointed at nothing.
 * @property ?int $pointed_by_integration_key_id The integration key that pointed it there, where a key called alone; null otherwise.
 * @property ?int $added_for_area_id The area a migration found it added for; nothing reads it, since the area it belongs to follows from its location (docs/design.md P6), and a new piece leaves it null.
 * @property ?int $tool_id The tool it is located at; null where it is not.
 * @property ?int $area_id The area it is located at; null where it is not.
 * @property ?int $release_id The release it was last ordered to run; null where it never was, or that release was deleted.
 * @property ?CarbonImmutable $release_ordered_at When it was ordered to run that release; null with the release.
 * @property ?int $release_ordered_by_person_id Who ordered it; null where an integration key called alone, or no order is kept.
 * @property ?int $release_ordered_by_integration_key_id The integration key that ordered it, where a key called alone; null otherwise.
 * @property ?string $release_back_from The one higher version the order goes back from, as it was stated; null for an order that moves forward.
 * @property ?string $release_fault The text of the last fault it reported about the update while the order stood; null for none.
 * @property ?CarbonImmutable $unlock_ends_at When an admin's unlock of it ends (HW-16); null while none was made, or it was locked or ended with what made it possible. One past its end is none, read from the clock.
 * @property ?CarbonImmutable $unlock_started_at When that unlock was made; null with it.
 * @property ?int $unlock_started_by_person_id Who made it; null where an integration key called alone, or none is kept.
 * @property ?int $unlock_started_by_integration_key_id The integration key that made it, where a key called alone; null otherwise.
 * @property ?CarbonImmutable $retired_at When it was retired; null while it is not.
 * @property CarbonImmutable $created_at When it was added.
 * @property CarbonImmutable $updated_at
 * @property-read ?Tool $tool
 * @property-read ?Area $area
 */
#[Table('hardware')]
#[Fillable(['name', 'type', 'added_by_person_id', 'added_by_integration_key_id', 'screen_layout', 'screen_values', 'demonstration_name', 'demonstration_ends_at', 'credential_types', 'settings', 'pointed_event_id', 'pointed_at', 'pointed_by_person_id', 'pointed_by_integration_key_id', 'added_for_area_id', 'tool_id', 'area_id', 'release_id', 'release_ordered_at', 'release_ordered_by_person_id', 'release_ordered_by_integration_key_id', 'release_back_from', 'release_fault', 'unlock_ends_at', 'unlock_started_at', 'unlock_started_by_person_id', 'unlock_started_by_integration_key_id', 'retired_at'])]
final class Hardware extends Model implements AuditedRecord, LimitedRecord, Referable
{
    use Audited;
    use HasPublicId;
    use UnderAreaLimit;
    use WritesMoments;

    /**
     * Each column's audit class: every one is ordinary.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'type' => AuditClass::Ordinary,
            'added_by_person_id' => AuditClass::Ordinary,
            'added_by_integration_key_id' => AuditClass::Ordinary,
            'screen_layout' => AuditClass::Ordinary,
            'screen_values' => AuditClass::Ordinary,
            'demonstration_name' => AuditClass::Ordinary,
            'demonstration_ends_at' => AuditClass::Ordinary,
            'credential_types' => AuditClass::Ordinary,
            'settings' => AuditClass::Ordinary,
            'pointed_event_id' => AuditClass::Ordinary,
            'pointed_at' => AuditClass::Ordinary,
            'pointed_by_person_id' => AuditClass::Ordinary,
            'pointed_by_integration_key_id' => AuditClass::Ordinary,
            'added_for_area_id' => AuditClass::Ordinary,
            'tool_id' => AuditClass::Ordinary,
            'area_id' => AuditClass::Ordinary,
            'release_id' => AuditClass::Ordinary,
            'release_ordered_at' => AuditClass::Ordinary,
            'release_ordered_by_person_id' => AuditClass::Ordinary,
            'release_ordered_by_integration_key_id' => AuditClass::Ordinary,
            'release_back_from' => AuditClass::Ordinary,
            'release_fault' => AuditClass::Ordinary,
            'unlock_ends_at' => AuditClass::Ordinary,
            'unlock_started_at' => AuditClass::Ordinary,
            'unlock_started_by_person_id' => AuditClass::Ordinary,
            'unlock_started_by_integration_key_id' => AuditClass::Ordinary,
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
            'added_by_person_id' => AuditReference::toRecord(Person::class),
            'added_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'pointed_event_id' => AuditReference::toRecord(Event::class),
            'pointed_by_person_id' => AuditReference::toRecord(Person::class),
            'pointed_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'added_for_area_id' => AuditReference::toRecord(Area::class),
            'tool_id' => AuditReference::toRecord(Tool::class),
            'area_id' => AuditReference::toRecord(Area::class),
            'release_id' => AuditReference::toRecord(HardwareRelease::class),
            'release_ordered_by_person_id' => AuditReference::toRecord(Person::class),
            'release_ordered_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'unlock_started_by_person_id' => AuditReference::toRecord(Person::class),
            'unlock_started_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The tool it is located at.
     *
     * @return BelongsTo<Tool, $this>
     */
    public function tool(): BelongsTo
    {
        return $this->belongsTo(Tool::class);
    }

    /**
     * The area it is located at.
     *
     * @return BelongsTo<Area, $this>
     */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    /**
     * The area it belongs to, where its chain starts: the area it is located at, or its tool's area;
     * null for none, as for a piece located nowhere.
     */
    #[\Override]
    public function limitArea(): ?Area
    {
        return match (true) {
            $this->tool_id !== null => $this->tool?->limitArea(),
            $this->area_id !== null => $this->area,
            default => null,
        };
    }

    /**
     * Its type.
     *
     * @throws \LogicException When the column holds a type the catalogue does not, which nothing writes.
     */
    public function typeOf(): HardwareType
    {
        return HardwareType::tryFrom($this->type) ?? throw new \LogicException('A piece of hardware is of a type the catalogue holds.');
    }

    /**
     * The types of credential it reads, in the order of their cases. A piece read while the migration
     * that adds the column is pending reads the codes a camera reads, which the migration gives every
     * piece on file.
     *
     * @return list<AccessCredentialType>
     *
     * @throws \LogicException When the column holds a type the catalogue does not, which nothing writes.
     */
    public function credentialTypes(): array
    {
        if ($this->credential_types === null) {
            return AccessCredentialType::codes();
        }

        return AccessCredentialType::inOrder(array_map(static fn (string $type): AccessCredentialType => AccessCredentialType::tryFrom($type) ?? throw new \LogicException('A piece of hardware reads types the catalogue holds.'), $this->credential_types));
    }

    /**
     * Read these types of credential, each once, in the order of their cases.
     *
     * @param  list<AccessCredentialType>  $types  The types, in any order.
     */
    public function readCredentialTypes(array $types): void
    {
        $this->credential_types = array_map(static fn (AccessCredentialType $type): string => $type->value, AccessCredentialType::inOrder($types));
    }

    /**
     * Its settings, every name its type states, by name, null where empty (HW-17).
     *
     * @return array<string, int|string|null>
     *
     * @throws \LogicException When the column holds a type the catalogue does not, which nothing writes.
     */
    public function settingValues(): array
    {
        return HardwareSettingValues::answered($this->typeOf(), $this->settings);
    }

    /**
     * Keep these settings, in place of those it had.
     *
     * @param  array<string, int|string|null>  $values  Every name its type states, as {@see HardwareSettingValues::kept()} gives them.
     */
    public function keepSettings(array $values): void
    {
        $this->settings = $values;
    }

    /**
     * What it is told to show while it waits; nothing set where the columns are null.
     *
     * @throws \InvalidArgumentException When the columns hold what no setting of them writes.
     */
    public function screen(): Screen
    {
        $values = [];
        foreach ($this->screen_values ?? [] as [$name, $value]) {
            $values[$name] = $value;
        }

        return new Screen($this->screen_layout ?? '', $values);
    }

    /**
     * Tell it to show this while it waits: both columns null for nothing set.
     *
     * @param  Screen  $screen  What it shows.
     */
    public function showOnScreen(Screen $screen): void
    {
        $this->screen_layout = $screen->isNone() ? null : $screen->layout;
        $values = [];
        foreach ($screen->values as $name => $value) {
            $values[] = [$name, $value];
        }
        $this->screen_values = $screen->isNone() ? null : $values;
    }

    /**
     * The demonstration it is in at a moment; null where it is in none, or the one it was in has ended.
     *
     * @param  \DateTimeInterface  $now  The moment.
     *
     * @throws \InvalidArgumentException When the columns hold a name no setting of them writes.
     */
    public function demonstrationAt(\DateTimeInterface $now): ?Demonstration
    {
        if ($this->demonstration_name === null || $this->demonstration_ends_at === null) {
            return null;
        }
        $demonstration = new Demonstration($this->demonstration_name, $this->demonstration_ends_at->toDateTimeImmutable());

        return $demonstration->lastsAt($now) ? $demonstration : null;
    }

    /**
     * The end of an admin's unlock of it that holds at a moment (HW-16); null where none was made, or the one
     * made has ended.
     *
     * @param  \DateTimeInterface  $now  The moment.
     */
    public function unlockEndsAt(\DateTimeInterface $now): ?\DateTimeImmutable
    {
        $ends = $this->unlock_ends_at?->toDateTimeImmutable();

        return $ends !== null && $ends > $now ? $ends : null;
    }

    /**
     * End an admin's unlock of it, as locking it does, or as what made it possible ending does (HW-16):
     * the four columns null. One that has ended by the moment, or none made, writes nothing.
     *
     * @param  \DateTimeInterface  $now  The moment.
     */
    public function endUnlock(\DateTimeInterface $now): void
    {
        if ($this->unlockEndsAt($now) === null) {
            return;
        }
        $this->unlock_ends_at = null;
        $this->unlock_started_at = null;
        $this->unlock_started_by_person_id = null;
        $this->unlock_started_by_integration_key_id = null;
    }

    /**
     * Put it in a demonstration, or in none: both columns null for none.
     *
     * @param  ?Demonstration  $demonstration  The demonstration; null for none.
     */
    public function demonstrate(?Demonstration $demonstration): void
    {
        $this->demonstration_name = $demonstration?->name;
        $this->demonstration_ends_at = $demonstration === null ? null : CarbonImmutable::instance($demonstration->endsAt)->utc();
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
            'added_by_person_id' => 'integer',
            'added_by_integration_key_id' => 'integer',
            'pointed_event_id' => 'integer',
            'pointed_by_person_id' => 'integer',
            'pointed_by_integration_key_id' => 'integer',
            'added_for_area_id' => 'integer',
            'tool_id' => 'integer',
            'area_id' => 'integer',
            'release_id' => 'integer',
            'release_ordered_by_person_id' => 'integer',
            'release_ordered_by_integration_key_id' => 'integer',
            'unlock_started_by_person_id' => 'integer',
            'unlock_started_by_integration_key_id' => 'integer',
            'screen_values' => 'array',
            'credential_types' => 'array',
            'settings' => 'array',
            'demonstration_ends_at' => 'immutable_datetime',
            'pointed_at' => 'immutable_datetime',
            'release_ordered_at' => 'immutable_datetime',
            'unlock_ends_at' => 'immutable_datetime',
            'unlock_started_at' => 'immutable_datetime',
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
