<?php

declare(strict_types=1);

namespace Plugins\Turnstile;

use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * The plugin's settings as saved, read once for each call (docs/design.md INT-6): the widget's site key,
 * which every visitor of a public sign-in or paying page is shown, and its secret key, which checks answers. Nothing here
 * comes from Laravel's configuration or the environment.
 *
 * A setting that is not set, or is not of the form Cloudflare gives it, is a refusal that names the
 * setting and never its value. The secret key is never shown in a dump.
 */
final readonly class TurnstileSettings
{
    /**
     * What a site key looks like: letters, digits, `_` and `-`. Its exact form is Cloudflare's, and only
     * this much of it is held, so the key is safe to write into a page.
     */
    public const string SITE_KEY = '/^[A-Za-z0-9_-]{1,100}$/';

    /**
     * @param  ?string  $siteKey  The widget's site key, where it is of its form.
     * @param  ?string  $secretKey  The widget's secret key, where it is set.
     */
    private function __construct(
        public ?string $siteKey,
        #[\SensitiveParameter] public ?string $secretKey,
    ) {}

    /**
     * Read the settings as saved.
     *
     * @param  PluginSettings  $settings  The plugin's settings.
     */
    public static function read(PluginSettings $settings): self
    {
        $site = self::filled($settings->text('siteKey'));

        return new self(
            $site !== null && preg_match(self::SITE_KEY, $site) === 1 ? $site : null,
            self::filled($settings->text('secretKey')),
        );
    }

    /**
     * Why no check can be shown with these settings, or null when one can.
     */
    public function showingRefusal(): ?Refusal
    {
        return $this->siteKey === null ? self::unset('siteKey', 'The widget\'s site key is not set, or is not one.') : null;
    }

    /**
     * Why no answer can be checked with these settings, or null when one can.
     */
    public function checkingRefusal(): ?Refusal
    {
        return $this->secretKey === null ? self::unset('secretKey', 'The widget\'s secret key is not set.') : null;
    }

    /**
     * The settings without the secret, for a dump.
     *
     * @return array{siteKey: ?string}
     */
    public function __debugInfo(): array
    {
        return ['siteKey' => $this->siteKey];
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
     * The refusal of a setting that is missing or of the wrong form.
     *
     * @param  string  $key  The setting.
     * @param  string  $why  Why, for an admin.
     */
    private static function unset(string $key, string $why): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $why.' Set it on the plugin\'s settings.', 'The plugin\'s settings are not complete.', [$key => $why]);
    }
}
