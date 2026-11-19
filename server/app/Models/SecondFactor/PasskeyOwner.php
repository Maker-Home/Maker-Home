<?php

declare(strict_types=1);

namespace App\Models\SecondFactor;

use App\Models\People\Person;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Passkey as LibraryPasskey;
use Laravel\Passkeys\Passkeys;

/**
 * A person as the passkeys library sees the owner of a passkey (docs/design.md D170): the library's
 * actions ask their owner for its passkeys, a stable handle, and the names an authenticator shows. It
 * reads the person's row and is never written: a person is changed only as {@see Person}, through the
 * audit path, and every write of this class throws.
 *
 * The handle is an HMAC of the row key under a key derived from the master key for this purpose alone,
 * which the second factor part hands it when it makes one, so the handle names nobody outside the
 * server. An authenticator shows the person's name.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 */
#[Table('people')]
final class PasskeyOwner extends Model implements PasskeyUser
{
    /** The key the handle is made with; null for an owner the library loaded by itself. */
    private ?string $handleKey = null;

    /**
     * The owner as the library reads it, for a person.
     *
     * @param  Person  $person  The person.
     * @param  string  $handleKey  The key the handle is made with, 32 raw bytes.
     */
    public static function of(Person $person, #[\SensitiveParameter] string $handleKey): self
    {
        $owner = new self;
        $owner->setRawAttributes(['id' => $person->id, 'public_id' => $person->public_id, 'name' => $person->display_name], true);
        $owner->exists = true;
        $owner->handleKey = $handleKey;

        return $owner;
    }

    /**
     * The person's passkeys, as the library's contract types them: of the passkey model the second
     * factor part names to the library, which is {@see Passkey}.
     *
     * @return HasMany<LibraryPasskey, Model>
     */
    #[\Override]
    public function passkeys(): HasMany
    {
        $related = $this->newRelatedInstance(Passkeys::passkeyModel());

        return $this->newHasMany($related->newQuery(), $this->asModel(), $related->qualifyColumn('person_id'), 'id');
    }

    /**
     * The owner as the library's contract types the owner of a passkey: a model.
     */
    private function asModel(): Model
    {
        return $this;
    }

    /**
     * Whether the person has a passkey.
     */
    #[\Override]
    public function hasPasskeysEnabled(): bool
    {
        return $this->passkeys()->exists();
    }

    /**
     * The stable handle an authenticator keeps for the person: no row key and nothing personal.
     *
     * @throws \LogicException For an owner made without the handle's key.
     */
    #[\Override]
    public function getPasskeyUserHandle(): string
    {
        if ($this->handleKey === null) {
            throw new \LogicException('A passkey owner is made with the key of its handle.');
        }

        return hash_hmac('sha256', 'person|'.$this->id, $this->handleKey, true);
    }

    /**
     * The person's name, which an authenticator shows.
     */
    #[\Override]
    public function getPasskeyDisplayName(): string
    {
        return $this->name;
    }

    /**
     * The person's name again: the account an authenticator lists.
     */
    #[\Override]
    public function getPasskeyUsername(): string
    {
        return $this->name;
    }

    /**
     * The row key, which is what the library compares a passkey's owner with.
     */
    #[\Override]
    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    /**
     * The row key.
     */
    #[\Override]
    public function getAuthIdentifier(): int
    {
        return $this->id;
    }

    /**
     * An owner has no password here.
     */
    #[\Override]
    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    /**
     * An owner has no password here.
     */
    #[\Override]
    public function getAuthPassword(): string
    {
        return '';
    }

    /**
     * An owner keeps no remember token.
     */
    #[\Override]
    public function getRememberToken(): string
    {
        return '';
    }

    /**
     * An owner keeps no remember token.
     *
     * @param  string  $value  The token offered; it is not kept.
     */
    #[\Override]
    public function setRememberToken(mixed $value): void {}

    /**
     * An owner keeps no remember token, so none is named.
     */
    #[\Override]
    public function getRememberTokenName(): string
    {
        return '';
    }

    /**
     * Never: a person is written as a person.
     *
     * @param  Builder<static>  $query  The model's query.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    protected function performInsert(Builder $query): never
    {
        throw new \LogicException('A passkey owner is read only; a person is written as a person.');
    }

    /**
     * Never: a person is written as a person.
     *
     * @param  Builder<static>  $query  The model's query.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    protected function performUpdate(Builder $query): never
    {
        throw new \LogicException('A passkey owner is read only; a person is written as a person.');
    }

    /**
     * Never: a person is written as a person.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    protected function performDeleteOnModel(): never
    {
        throw new \LogicException('A passkey owner is read only; a person is written as a person.');
    }
}
