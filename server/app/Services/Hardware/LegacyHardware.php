<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HardwareType;
use App\Http\Middleware\LimitRequestTime;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Settings\SettingsStore;
use App\Support\Hardware\HardwareSettings;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Legacy hardware (docs/design.md SEC-68, HW-2): hardware in place that cannot speak HTTPS, which a type of
 * the catalogue says of itself ({@see HardwareType::plainHttp()}). It calls over plain HTTP while the
 * setting `legacyHardwarePlainHttpEnabled` allows it. This is not secure, it is known not to be, and it is
 * kept only until the legacy hardware is removed.
 *
 * Whether any is in use, and whether any is left, is worked out when asked, never stored (P6). Legacy
 * hardware is in use while some piece of a type that states plain HTTP is not retired, with a key or not
 * yet: the setting may be turned on only then, so a piece is added, the setting turned on, and the piece
 * then set up by a key sent to it (HW-4). It is left while such a piece, not retired, has a key that is not
 * revoked; a key that ended by its own date still counts, until it is revoked or its piece retired. The
 * setting is turned off by the system in the change that revokes the last working key of legacy hardware,
 * and in the change that retires the last piece of it in use, in that change's own transaction, through the one settings
 * store, so it is audited with the actor of that change; nobody is asked the permission to change settings
 * for it, since it can only close. The revoker takes the named lock itself before it asks whether any is
 * left, after the tool rows, the key's and the piece's, and an admin's write of the setting takes the same
 * lock first ({@see HardwareSettings::LEGACY_LOCK}), so a turning on and the last revoke go one after the
 * other and end with the setting off.
 */
final readonly class LegacyHardware
{
    /**
     * @param  ConnectionResolverInterface  $connections  The revoke's transaction. Its default connection is asked at each call.
     * @param  NamedLock  $locks  The lock a writer of the setting takes too.
     * @param  SettingsStore  $settings  Reads the setting as stored and turns it off.
     * @param  SettingsReader  $reader  How long a writer waits for the lock.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private SettingsStore $settings,
        private SettingsReader $reader,
    ) {}

    /**
     * Whether legacy hardware is in use: a piece, not retired, of a type that states plain HTTP, with a key
     * or none yet. The setting may be turned on only while it is. One statement.
     */
    public function anyInUse(): bool
    {
        return Hardware::query()->whereIn('type', self::plainTypes())->whereNull('retired_at')->exists();
    }

    /**
     * Whether legacy hardware is left: a piece, not retired, of a type that states plain HTTP, with a key
     * that is not revoked. One statement.
     */
    public function anyLeft(): bool
    {
        return Hardware::query()
            ->whereIn('type', self::plainTypes())
            ->whereNull('retired_at')
            ->whereExists(static fn (QueryBuilder $keys): QueryBuilder => $keys->selectRaw('1')->from('integration_keys')->whereColumn('integration_keys.hardware_id', 'hardware.id')->whereNull('integration_keys.revoked_at'))
            ->exists();
    }

    /**
     * Whether a key is tied to hardware whose type states plain HTTP. One statement.
     *
     * @param  PublicId  $integrationKeyId  The key's id.
     */
    public function keyStatesPlainHttp(PublicId $integrationKeyId): bool
    {
        return Hardware::query()
            ->whereIn('type', self::plainTypes())
            ->whereIn('id', IntegrationKey::query()->select('hardware_id')->where('public_id', $integrationKeyId->value))
            ->exists();
    }

    /**
     * Turn the setting off where a key of a legacy piece was just revoked and none is left. The caller is
     * inside the revoke's transaction, with its actor set, and holds the rows of the tools, the key and the
     * piece already: the named lock comes after them, then the question, then the setting's own lock.
     *
     * @param  Hardware  $piece  The piece whose key was revoked.
     *
     * @throws \RuntimeException When the lock is held past the wait.
     * @throws \LogicException When the setting refuses to be turned off, so the revoke rolls back.
     */
    public function keyRevoked(Hardware $piece): void
    {
        if (! $piece->typeOf()->plainHttp()) {
            return;
        }
        $this->lock();
        if (! $this->anyLeft()) {
            $this->turnOff();
        }
    }

    /**
     * Turn the setting off where a legacy piece was just retired and none is in use. The caller is inside
     * the retire's transaction, with its actor set, and holds the piece's row and has saved it retired: the
     * named lock comes after it, as for a revoke.
     *
     * @param  Hardware  $piece  The piece retired.
     *
     * @throws \RuntimeException When the lock is held past the wait.
     * @throws \LogicException When the setting refuses to be turned off, so the retire rolls back.
     */
    public function pieceRetired(Hardware $piece): void
    {
        if (! $piece->typeOf()->plainHttp()) {
            return;
        }
        $this->lock();
        if (! $this->anyInUse()) {
            $this->turnOff();
        }
    }

    /**
     * Take the lock a writer of the setting takes first, for the caller's transaction.
     *
     * @throws \RuntimeException When the lock is held past the wait.
     */
    private function lock(): void
    {
        $wait = (float) max(1, $this->reader->integer(LimitRequestTime::SETTING));
        if (! $this->locks->acquireForTransaction(HardwareSettings::LEGACY_LOCK, $wait, $this->connections->connection())) {
            throw new \RuntimeException('Another change to plain HTTP for legacy hardware did not finish in time.');
        }
    }

    /**
     * Turn the setting off where it is stored on, as the system.
     *
     * @throws \LogicException When the setting refuses to be turned off, so the change rolls back.
     */
    private function turnOff(): void
    {
        $declaration = $this->settings->declared(HardwareSettings::PLAIN_HTTP_ENABLED) ?? throw new \LogicException('The hardware part declares its setting.');
        if ($this->settings->storedValue($declaration) === true) {
            if ($this->settings->set($declaration, false) instanceof Refusal) {
                throw new \LogicException('Plain HTTP for legacy hardware could not be turned off; the change is rolled back.');
            }
        }
    }

    /**
     * The types that state plain HTTP, by their values.
     *
     * @return list<string>
     */
    private static function plainTypes(): array
    {
        return array_values(array_map(static fn (HardwareType $type): string => $type->value, array_filter(HardwareType::cases(), static fn (HardwareType $type): bool => $type->plainHttp())));
    }
}
