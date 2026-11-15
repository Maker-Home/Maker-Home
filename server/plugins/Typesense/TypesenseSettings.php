<?php

declare(strict_types=1);

namespace Plugins\Typesense;

use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * The plugin's settings as saved, read once for each call (docs/design.md INT-6): the engine's address,
 * on the system's own network, and the key the plugin calls it with. Nothing here comes from Laravel's
 * configuration or the environment.
 *
 * A setting that is not set is a refusal that names the setting and never its value. The key is never
 * shown in a dump.
 */
final readonly class TypesenseSettings
{
    /** The setting that holds the engine's address. */
    public const string ADDRESS = 'address';

    /** The setting that holds the key. */
    public const string API_KEY = 'apiKey';

    /**
     * @param  ?string  $address  The engine's address, with no slash at its end.
     * @param  ?string  $apiKey  The key.
     */
    private function __construct(
        public ?string $address,
        #[\SensitiveParameter] public ?string $apiKey,
    ) {}

    /**
     * Read the settings as saved.
     *
     * @param  PluginSettings  $settings  The plugin's settings.
     */
    public static function read(PluginSettings $settings): self
    {
        $address = self::filled($settings->text(self::ADDRESS));

        return new self($address === null ? null : rtrim($address, '/'), self::filled($settings->text(self::API_KEY)));
    }

    /**
     * Why the engine cannot be called with these settings, or null when it can: both are set.
     */
    public function refusal(): ?Refusal
    {
        if ($this->address === null) {
            return self::unset(self::ADDRESS, 'The search engine\'s address is not set.');
        }
        if ($this->apiKey === null) {
            return self::unset(self::API_KEY, 'The search engine\'s key is not set.');
        }

        return null;
    }

    /**
     * The settings without the key, for a dump.
     *
     * @return array<string, ?string>
     */
    public function __debugInfo(): array
    {
        return ['address' => $this->address];
    }

    /**
     * A text that is set and not blank, else null.
     *
     * @param  ?string  $value  The value as saved.
     */
    private static function filled(#[\SensitiveParameter] ?string $value): ?string
    {
        return $value === null || trim($value) === '' ? null : trim($value);
    }

    /**
     * The refusal of a setting that is missing.
     *
     * @param  string  $key  The setting.
     * @param  string  $why  Why, for an admin.
     */
    private static function unset(string $key, string $why): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $why.' Set it on the plugin\'s settings.', 'The plugin\'s settings are not complete.', [$key => $why]);
    }
}
