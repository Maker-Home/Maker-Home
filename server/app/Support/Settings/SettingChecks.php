<?php

declare(strict_types=1);

namespace App\Support\Settings;

use App\Services\Settings\SettingsStore;
use Closure;

/**
 * What a setting's value must be beyond its type, as the part that declares it says (docs/design.md
 * OPS-16): a time zone that exists, a currency code, a level of the log. One check a setting at most,
 * registered in the declaring part's service provider beside the declaration, and asked by
 * {@see SettingsStore} before every write. One per process, bound as a singleton.
 */
final class SettingChecks
{
    /** @var array<string, Closure(string|int|bool|array<array-key, mixed>): ?string> */
    private array $checks = [];

    /** @var array<string, string> The lock a writer of a setting takes before its check, by the setting's name. */
    private array $firstLocks = [];

    /**
     * Add the check of one setting.
     *
     * @param  string  $name  The setting's name.
     * @param  Closure(string|int|bool|array<array-key, mixed>): ?string  $check  Given a value of the
     *                                                                            declared type, what is wrong with it, or null when nothing is.
     *
     * @throws \LogicException When the setting has a check already.
     */
    public function add(string $name, Closure $check): void
    {
        if (isset($this->checks[$name])) {
            throw new \LogicException("The setting {$name} is given two checks.");
        }
        $this->checks[$name] = $check;
    }

    /**
     * Have every writer of a setting take a named lock before its value is checked, for a check that reads
     * what another writer changes under the same lock: a setting that names a plugin is checked against
     * the plugin's state, which every change of state holds its own lock to change, so the two never
     * pass at one moment on what each read before the other committed.
     *
     * @param  string  $name  The setting's name.
     * @param  string  $lock  The lock, held until the writer's transaction ends.
     *
     * @throws \LogicException When the setting is given a lock already.
     */
    public function lockFirst(string $name, string $lock): void
    {
        if (isset($this->firstLocks[$name])) {
            throw new \LogicException("The setting {$name} is given two locks.");
        }
        $this->firstLocks[$name] = $lock;
    }

    /**
     * The lock a writer of a setting takes before its check; null when it takes none.
     *
     * @param  string  $name  The setting's name.
     */
    public function firstLockOf(string $name): ?string
    {
        return $this->firstLocks[$name] ?? null;
    }

    /**
     * The check of a whole number that must be at least some floor: a number the part cannot work with
     * (a size of 0 that refuses every request, a limit of 0, a negative count of days) is refused before it
     * is stored, since nothing but the API can set it back.
     *
     * @param  int  $minimum  The least value the part works with.
     * @return Closure(string|int|bool|array<array-key, mixed>): ?string
     */
    public static function atLeast(int $minimum): Closure
    {
        return static fn (string|int|bool|array $value): ?string => is_int($value) && $value >= $minimum ? null : "This setting is a whole number of at least {$minimum}.";
    }

    /**
     * The check of a whole number that must lie between a floor and a ceiling, both included: a number
     * past the ceiling would undo a limit something else sets, such as a request's time beyond the web
     * server's.
     *
     * @param  int  $minimum  The least value the part works with.
     * @param  int  $maximum  The greatest.
     * @return Closure(string|int|bool|array<array-key, mixed>): ?string
     */
    public static function between(int $minimum, int $maximum): Closure
    {
        return static fn (string|int|bool|array $value): ?string => is_int($value) && $value >= $minimum && $value <= $maximum ? null : "This setting is a whole number from {$minimum} to {$maximum}.";
    }

    /**
     * What is wrong with a value, for the person who sent it.
     *
     * @param  string  $name  The setting's name.
     * @param  string|int|bool|array<array-key, mixed>  $value  A value of the declared type.
     * @return ?string Null when the value may be stored.
     */
    public function problem(string $name, string|int|bool|array $value): ?string
    {
        $check = $this->checks[$name] ?? null;

        return $check === null ? null : $check($value);
    }
}
