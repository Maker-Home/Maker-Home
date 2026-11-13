<?php

declare(strict_types=1);

namespace App\Support\Settings;

use App\Contracts\Settings\ReencryptableStore;
use Closure;

/**
 * Every place values are kept encrypted under the master key (docs/design.md SEC-64), as each part
 * registers its own in its service provider. One per process, bound as a singleton. A store is given as a
 * maker, so listing the commands never needs a master key.
 */
final class ReencryptableStores
{
    /** @var array<string, Closure(): ReencryptableStore> The makers, by a key of the part's own. */
    private array $makers = [];

    /**
     * Add one store.
     *
     * @param  string  $key  A name unique across the system, such as `settings`.
     * @param  Closure(): ReencryptableStore  $maker  Makes the store when the command runs.
     *
     * @throws \LogicException When the key is registered already.
     */
    public function add(string $key, Closure $maker): void
    {
        if (isset($this->makers[$key])) {
            throw new \LogicException("The re-encryptable store {$key} is registered twice.");
        }
        $this->makers[$key] = $maker;
    }

    /**
     * Every store, in the order the parts registered them.
     *
     * @return list<ReencryptableStore>
     */
    public function all(): array
    {
        return array_values(array_map(static fn (Closure $maker): ReencryptableStore => $maker(), $this->makers));
    }
}
