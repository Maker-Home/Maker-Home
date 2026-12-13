<?php

declare(strict_types=1);

namespace App\Models\People;

use App\Contracts\AuditedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Enums\People\ProfileFieldType;
use App\Enums\People\ProfileFieldVisibility;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Services\People\ProfileFields;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A field the organization defines for people's profiles (docs/design.md MEM-13): its key, its name, its
 * type and, for a type that chooses from a list, its choices, who
 * sees a person's value of it, and whether a member may show their value in the website directory and be found
 * by it there (DIR-1, DIR-3). A field is retired, never removed: a retired field takes no value, shows
 * none and keeps its key, and the values written before stay as they were. Written only through
 * {@see ProfileFields}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $key Chosen by an admin, lowerCamelCase, never changed.
 * @property string $name
 * @property ProfileFieldType $type What a value of it is, chosen when it is made and never changed.
 * @property ?list<string> $choices The choices of a field of a type that has them, in the order people see them; null for the others.
 * @property ProfileFieldVisibility $visibility
 * @property bool $in_website_directory Whether a member may show their value in the website directory.
 * @property ?CarbonImmutable $retired_at When it was retired; null while it is in use.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('profile_fields')]
#[Fillable(['key', 'name', 'type', 'choices', 'visibility', 'in_website_directory', 'retired_at'])]
final class ProfileField extends Model implements AuditedRecord, Referable
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of a field's definition is a person's.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'key' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'type' => AuditClass::Ordinary,
            'choices' => AuditClass::Ordinary,
            'visibility' => AuditClass::Ordinary,
            'in_website_directory' => AuditClass::Ordinary,
            'retired_at' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * The key names the field in every entry, where its public id does not.
     *
     * @return list<string>
     */
    #[\Override]
    public static function auditNamingFields(): array
    {
        return ['key'];
    }

    /**
     * Whether a member may show a value of it in the website directory now: it is in use, offered there, and of a
     * class that may be shown there.
     */
    public function showsInWebsiteDirectory(): bool
    {
        return $this->retired_at === null && $this->in_website_directory && $this->visibility->mayBeShownInWebsiteDirectory();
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
            'type' => ProfileFieldType::class,
            'choices' => 'array',
            'visibility' => ProfileFieldVisibility::class,
            'in_website_directory' => 'boolean',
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
     * The name a reference gives it: its name.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->name;
    }
}
