<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Providers;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeProviderSettingsRequest;
use App\ApiClient\Provider;
use App\ApiClient\ProviderSetting;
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
 * Only what the person changed is sent, each value as the type the manifest declares and never as the
 * type of the value set now, so a setting with no value yet can be given its first: a whole number and a
 * number go as numbers, a yes or no ticked or not goes as true or false, and text and an address go as
 * text. What does not read as its type goes as the text typed, and the API says what is wrong with it.
 * An ordinary setting emptied is sent as null, which removes its value; a yes or no never set and left
 * unticked is left as it is. A secret is sent only where something was typed into it, so an emptied
 * secret field is left unchanged, and is removed (sent as null) only where its "clear" tick is set. A
 * secret is never kept as old input or drawn back into the page. The API takes only the keys the
 * manifest declares and says what is wrong with any other.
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
     * @param  Request  $request  The form, with `settings[<key>]` and, for a secret to remove, `clear[<key>]`.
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
        $changes = self::changes($provider, $typed, array_keys(array_filter(FormInput::named($request, 'clear'), static fn (string $tick): bool => $tick === '1')));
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
     * The settings to send: each one the person changed, as the type its manifest declares.
     *
     * @param  Provider  $provider  The provider as it stands.
     * @param  array<string, string>  $typed  What was typed, by key.
     * @param  list<string>  $cleared  The secrets whose "clear" tick was set.
     * @return array<string, string|int|float|bool|null>
     */
    public static function changes(Provider $provider, #[\SensitiveParameter] array $typed, array $cleared = []): array
    {
        $changes = [];
        foreach ($provider->settings as $setting) {
            $text = $typed[$setting->key] ?? null;
            if ($setting->secret) {
                if (in_array($setting->key, $cleared, true) && $setting->isSet) {
                    $changes[$setting->key] = null;
                } elseif ($text !== null && $text !== '') {
                    $changes[$setting->key] = $text;
                }

                continue;
            }
            if ($text === null || $text === self::shown($setting->value)) {
                continue;
            }
            $type = $setting->type instanceof ProviderSettingType ? $setting->type : ProviderSettingType::Text;
            if ($type === ProviderSettingType::Boolean && $setting->value === null && $text === '0') {
                continue;
            }
            $changes[$setting->key] = self::typedAs($type, $text);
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
     * The type a setting's field is drawn as: the one its manifest declares, or text for a type this
     * client does not know, which a newer server may send.
     *
     * @param  ProviderSetting  $setting  The setting.
     */
    public static function fieldType(ProviderSetting $setting): ProviderSettingType
    {
        return $setting->type instanceof ProviderSettingType ? $setting->type : ProviderSettingType::Text;
    }

    /**
     * What was typed, as the type the manifest declares: text where it does not read as that type,
     * which the API then refuses in its own words; null for an emptied field.
     *
     * @param  ProviderSettingType  $type  The declared type.
     * @param  string  $text  What was typed.
     */
    private static function typedAs(ProviderSettingType $type, string $text): string|int|float|bool|null
    {
        if ($text === '' && $type !== ProviderSettingType::Boolean) {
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
