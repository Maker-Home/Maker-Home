<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Providers;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeProviderSettingsRequest;
use App\ApiClient\Provider;
use App\ApiClient\ProviderSettingType;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\ProofFor;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Sends a provider's settings form (docs/design.md INT-6, SEC-4), by `changeProviderSettings`, which
 * asks for a fresh proof each time.
 *
 * Only what the person changed is sent. A secret is sent only where something was typed into it, and is
 * never kept as old input or drawn back into the page; an ordinary setting is sent where it differs from
 * what is set, in the type the API says the setting has (a whole number, a number, yes or no), whether a
 * value is set yet or not, and emptied it is sent as null. What does not read as that type is sent as
 * typed, and the API says what is wrong with it in its own words, as it does for any key the manifest
 * does not declare.
 */
final readonly class ChangeProviderSettings
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenAnswers  $answers  Settles the call.
     * @param  AdminFeedback  $feedback  What the page says when nothing was changed.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenAnswers $answers,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send the changed settings.
     *
     * @param  Request  $request  The form, with `settings[<key>]`.
     * @param  string  $providerId  The installed provider's id.
     */
    public function __invoke(Request $request, string $providerId): RedirectResponse|Response
    {
        $provider = $this->api->readProvider($providerId);
        if (! $provider instanceof Provider) {
            return $this->answers->unreadable($provider, 'readProvider', 'Provider');
        }
        $page = $this->urls->route('admin.providers.show', ['providerId' => $providerId]);
        $typed = FormInput::named($request, 'settings');
        $changes = self::changes($provider, $typed);
        if ($changes === []) {
            $this->feedback->done('Nothing was changed.');

            return new RedirectResponse($page, 303);
        }

        return $this->answers->settle(
            $this->api->changeProviderSettings($providerId, new ChangeProviderSettingsRequest($changes)),
            'changeProviderSettings',
            $page,
            'The settings were saved.',
            new ProofFor(['providerId' => $providerId], $request),
            ['settings' => self::withoutSecrets($provider, $typed)],
        );
    }

    /**
     * The settings to send: each one the person changed, in the setting's type.
     *
     * @param  Provider  $provider  The provider as it stands.
     * @param  array<string, string>  $typed  What was typed, by key.
     * @return array<string, string|int|float|bool|null>
     */
    public static function changes(Provider $provider, #[\SensitiveParameter] array $typed): array
    {
        $changes = [];
        foreach ($provider->settings as $setting) {
            $text = $typed[$setting->key] ?? null;
            if ($text === null) {
                continue;
            }
            if ($setting->secret) {
                if ($text !== '') {
                    $changes[$setting->key] = $text;
                }

                continue;
            }
            if ($text === self::shown($setting->value)) {
                continue;
            }
            $changes[$setting->key] = self::typedAs($setting->type, $text);
        }

        return $changes;
    }

    /**
     * A setting's value as its field shows it.
     *
     * @param  string|int|float|bool|null  $value  The value set.
     */
    public static function shown(string|int|float|bool|null $value): string
    {
        return match (true) {
            $value === null => '',
            $value === true => '1',
            $value === false => '0',
            default => (string) $value,
        };
    }

    /**
     * What was typed, in the setting's type: text where it does not read as that type, which the API
     * then refuses in its own words; null for an emptied field.
     *
     * @param  ProviderSettingType|string  $type  The setting's type, as the API gives it; a type this
     *                                            client does not know is sent as text.
     * @param  string  $text  What was typed.
     */
    private static function typedAs(ProviderSettingType|string $type, string $text): string|int|float|bool|null
    {
        if ($text === '') {
            return null;
        }

        return match (true) {
            $type === ProviderSettingType::Boolean && in_array($text, ['0', '1'], true) => $text === '1',
            $type === ProviderSettingType::Integer && preg_match('/^-?\d+$/', $text) === 1 => (int) $text,
            $type === ProviderSettingType::Number && is_numeric($text) => (float) $text,
            default => $text,
        };
    }

    /**
     * What was typed, without the secret settings, to fill the form again after a refusal.
     *
     * @param  Provider  $provider  The provider.
     * @param  array<string, string>  $typed  What was typed.
     * @return array<string, string>
     */
    private static function withoutSecrets(Provider $provider, #[\SensitiveParameter] array $typed): array
    {
        foreach ($provider->settings as $setting) {
            if ($setting->secret) {
                unset($typed[$setting->key]);
            }
        }

        return $typed;
    }
}
