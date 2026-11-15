<?php

declare(strict_types=1);

namespace App\Models\IntegrationKeys;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyKind;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\SignIn\Client;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyDemonstrations;
use App\Services\IntegrationKeys\KeyScreens;
use App\Support\Audit\AuditReference;
use App\Support\IntegrationKeys\KeyDemonstration;
use App\Support\IntegrationKeys\KeyScreen;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An integration key (docs/design.md API-22, API-17, PRM-12): a named credential for something that is
 * not a person. Made, changed, replaced, revoked, found and listed only through
 * {@see IntegrationKeyService}.
 *
 * The key's text is `mhk_<short id>_<secret>`. The record keeps the short id, by which a presented key is
 * found, and the secret's SHA-256 hash, a secret to the audit trail, which says only that it changed. It
 * is live while it is not revoked and its end, if it has one, is still to come. Its kind follows from
 * its permissions and is not stored. A stored permission the catalogue no longer holds is left out of
 * what it was given, so such a key holds less and never more; a renamed permission is a migration of
 * the column. A frontend's key that holds the mark of a first-party frontend names the one registered
 * client it serves, set when it is made and never changed; no other key names one (API-17, API-13).
 * What it is told to show while it waits is a layout's name and its values ({@see KeyScreen}), kept in
 * two columns, the values as a list of name and value in the order given, as its permissions are a list;
 * both are null while nothing is set. That is set only through {@see KeyScreens}. A demonstration it is
 * in ({@see KeyDemonstration}) is its name and its end, both null while it is in none, set only through
 * {@see KeyDemonstrations}; one past its end is none, read from the clock, and the columns stay.
 *
 * @property int $id
 * @property string $public_id
 * @property string $short_code The short id in the key's text.
 * @property string $name What the admin called it.
 * @property list<string> $permissions The catalogue keys of what it was given.
 * @property string $secret_hash The SHA-256 of the secret, in hexadecimal.
 * @property ?CarbonImmutable $ends_at When it stops working; null for no end.
 * @property ?int $expected_every_seconds How often it is expected to call at least; null for no expectation.
 * @property string $made_by_person The public id of the person who made it or last replaced it.
 * @property ?string $client_id The public id of the client a marked frontend's key serves; null for any other key.
 * @property ?CarbonImmutable $revoked_at When it was revoked; null while it is not.
 * @property ?string $screen_layout The layout its screen is told to show; null while nothing is set.
 * @property ?list<array{0: string, 1: string}> $screen_values Each value its screen is told to show, as its name and the value, in the order given; null while nothing is set.
 * @property ?string $demonstration_name What it plays in a demonstration; null while it is in none.
 * @property ?CarbonImmutable $demonstration_ends_at When that demonstration ends by itself; null while it is in none.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('integration_keys')]
#[Fillable(['short_code', 'name', 'permissions', 'secret_hash', 'ends_at', 'expected_every_seconds', 'made_by_person', 'client_id', 'revoked_at', 'screen_layout', 'screen_values', 'demonstration_name', 'demonstration_ends_at'])]
final class IntegrationKey extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;

    /**
     * How a moment is given to the database: with its microseconds and its offset, so the session's own
     * time zone cannot shift it and the columns' precision is kept.
     */
    public const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * The format the model writes its moments in.
     */
    #[\Override]
    public function getDateFormat(): string
    {
        return self::MOMENT_FORMAT;
    }

    /**
     * Each column's audit class: the secret's hash is a secret, so the trail never holds it (AUD-9).
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'short_code' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'permissions' => AuditClass::Ordinary,
            'secret_hash' => AuditClass::Secret,
            'ends_at' => AuditClass::Ordinary,
            'expected_every_seconds' => AuditClass::Ordinary,
            'made_by_person' => AuditClass::Ordinary,
            'client_id' => AuditClass::Ordinary,
            'revoked_at' => AuditClass::Ordinary,
            'screen_layout' => AuditClass::Ordinary,
            'screen_values' => AuditClass::Ordinary,
            'demonstration_name' => AuditClass::Ordinary,
            'demonstration_ends_at' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the client a marked frontend's key serves, by its id, which
     * is also its key.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['client_id' => AuditReference::toRecord(Client::class)];
    }

    /**
     * What it was given, as the catalogue's cases, in the order given, leaving out a value the catalogue
     * no longer holds.
     *
     * @return list<Permission>
     */
    public function givenPermissions(): array
    {
        $given = [];
        foreach ($this->permissions as $value) {
            $permission = Permission::tryFrom($value);
            if ($permission !== null) {
                $given[] = $permission;
            }
        }

        return $given;
    }

    /**
     * What it is for, as its permissions say (API-17).
     *
     * @throws \LogicException When its permissions fit no kind, which making a key never allows.
     */
    public function kind(): IntegrationKeyKind
    {
        return IntegrationKeyKind::of($this->givenPermissions())
            ?? throw new \LogicException('A key\'s permissions fit no kind: the frontend\'s permission is held alone or with the mark.');
    }

    /**
     * Whether it works at a moment: not revoked, and not past its end.
     *
     * @param  CarbonImmutable  $now  The moment.
     */
    public function isLiveAt(CarbonImmutable $now): bool
    {
        return $this->revoked_at === null && ($this->ends_at === null || $this->ends_at->greaterThan($now));
    }

    /**
     * What it is told to show while it waits; nothing set where the columns are null.
     *
     * @throws \InvalidArgumentException When the columns hold what no setting of them writes.
     */
    public function screen(): KeyScreen
    {
        $values = [];
        foreach ($this->screen_values ?? [] as [$name, $value]) {
            $values[$name] = $value;
        }

        return new KeyScreen($this->screen_layout ?? '', $values);
    }

    /**
     * Tell it to show this while it waits: both columns null for nothing set.
     *
     * @param  KeyScreen  $screen  What it shows.
     */
    public function showOnScreen(KeyScreen $screen): void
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
    public function demonstrationAt(\DateTimeInterface $now): ?KeyDemonstration
    {
        if ($this->demonstration_name === null || $this->demonstration_ends_at === null) {
            return null;
        }
        $demonstration = new KeyDemonstration($this->demonstration_name, $this->demonstration_ends_at->toDateTimeImmutable());

        return $demonstration->lastsAt($now) ? $demonstration : null;
    }

    /**
     * Put it in a demonstration, or in none: both columns null for none.
     *
     * @param  ?KeyDemonstration  $demonstration  The demonstration; null for none.
     */
    public function demonstrate(?KeyDemonstration $demonstration): void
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
            'permissions' => 'array',
            'screen_values' => 'array',
            'expected_every_seconds' => 'integer',
            'ends_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'demonstration_ends_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
