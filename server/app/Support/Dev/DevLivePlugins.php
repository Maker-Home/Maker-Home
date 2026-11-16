<?php

declare(strict_types=1);

namespace App\Support\Dev;

use App\Enums\EnvironmentName;

/**
 * The plugins one development machine is allowed, on purpose, to use with their real outside systems
 * (docs/design.md D279, R676, OPS-6; dev/README.md): the names MH_DEV_LIVE_PLUGINS gives, separated by
 * commas, as config `app.development.live_plugins` holds them. That variable is read only where the server
 * runs as a development site; a test run and production never read it, and their list is empty whatever it
 * says. The registry lets a plugin named here run on that site, and says so in the log when the site starts.
 */
final readonly class DevLivePlugins
{
    /**
     * @param  list<string>  $names  The plugins' names, each once, in the order given.
     */
    public function __construct(public array $names = []) {}

    /**
     * The names the variable gives, for the configuration: none outside a development site.
     *
     * @param  EnvironmentName  $environment  Where the server runs.
     * @param  ?string  $value  The variable's value; null when it is unset.
     * @return list<string>
     */
    public static function namesFrom(EnvironmentName $environment, ?string $value): array
    {
        if ($environment !== EnvironmentName::Local || $value === null) {
            return [];
        }
        $names = [];
        foreach (explode(',', $value) as $name) {
            $name = trim($name);
            if ($name !== '' && ! in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Whether a plugin is named.
     *
     * @param  string  $name  The plugin's name.
     */
    public function allows(string $name): bool
    {
        return in_array($name, $this->names, true);
    }
}
