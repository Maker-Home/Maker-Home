<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Services\Settings\SettingsStore;
use App\Support\Refusal;
use App\Support\Settings\SettingView;
use Illuminate\Database\ConnectionInterface;

/**
 * Settings set for a test and for the browser stage (docs/codingStandards.md, Tests), through the one
 * store every setting is written by, with the check its part declares for it. The browser stage's setup
 * uses it to give the stage's one source address room for every spec's sign-ins in a minute.
 *
 * The caller sets who is acting, as with {@see PersonFixture}.
 */
final readonly class SettingFixture
{
    /**
     * @param  SettingsStore  $settings  Writes the setting.
     * @param  ConnectionInterface  $database  The transaction the write runs in.
     */
    public function __construct(
        private SettingsStore $settings,
        private ConnectionInterface $database,
    ) {}

    /**
     * Set one setting to a value.
     *
     * @param  string  $name  The setting's name, as its part declares it.
     * @param  string|int|bool|array<array-key, mixed>  $value  Its new value, of the setting's type: a list or
     *                                                          an object for a structured one.
     * @return array{name: string, value: string|int|bool|array<array-key, mixed>}
     *
     * @throws \InvalidArgumentException For a setting nobody declares, or a value its check refuses.
     */
    public function set(string $name, string|int|bool|array $value): array
    {
        $declaration = $this->settings->declared($name);
        if ($declaration === null) {
            throw new \InvalidArgumentException("No part declares the setting {$name}.");
        }
        $set = $this->database->transaction(fn (): SettingView|Refusal => $this->settings->set($declaration, $value));
        if ($set instanceof Refusal) {
            throw new \InvalidArgumentException("The setting {$name} refused the value: {$set->devMessage}");
        }

        return ['name' => $name, 'value' => $value];
    }
}
