<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Plugins;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangePluginSettingsRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Plugin;
use App\ApiClient\PluginSetting;
use App\ApiClient\PluginSettingChoice;
use App\ApiClient\PluginSettingPick;
use App\ApiClient\PluginSettingType;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\PluginPage;
use App\Support\Admin\ReauthenticationFor;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `PATCH /admin/plugins/{pluginId}`: the Save of a plugin's page, which is its form ({@see ShowPlugin};
 * docs/design.md INT-6, SEC-4), by `changePluginSettings`, one call, which asks for a reauthentication each
 * time.
 *
 * Only what the person changed is sent. The form carries each field's value as the page drew it
 * (`drawn[<key>]`), and a field is sent only where what was sent differs from that: never because the
 * plugin was changed by someone else since the page was drawn, so opening and saving a page changes
 * nothing the person did not touch. A field the form drew no value for, which no form of this page sends,
 * is compared with the plugin as it stands. A form sent with nothing changed calls nothing.
 *
 * Each value goes as the type the manifest declares and never as the type of the value set now, so a
 * setting with no value yet can be given its first: a whole number and a number go as numbers, and text
 * and an address go as text. A yes or no is three choices, not set, yes and no, sent as null, true or
 * false, so a yes or no never set can be given no, and one set can be put back to not set. What does not
 * read as its type goes as the text typed, and the API says what is wrong with it; so does a whole number
 * longer than PHP holds exactly, never cast to the largest one. An ordinary setting emptied is sent as
 * null, which removes its value. A secret is sent only where something was typed into it, as its declared
 * type, so an emptied secret field is left unchanged, and is removed (sent as null) only where its "clear"
 * tick is set. A secret is never drawn, never kept as old input and never drawn back into the page, not
 * even by the Cancel of the dialog that confirms it is you, which is started with no form to put back. The
 * API takes only the keys the manifest declares and says what is wrong with any other.
 *
 * A setting picked from the plugin's list (INT-17) is sent among the picks: its id, as the picker holds it
 * (`picks[<key>]`), with the name the picker shows (`pickNames[<key>]`), where the id differs from the one
 * drawn (`drawnPicks[<key>]`), and null where it was cleared. A map of picks, a table of the core's entries
 * by the fields the manifest declares, is sent whole where any of its cells differs from the map drawn
 * (`drawnMaps[<key>]`): each pick by its id and name (`maps[<key>][<entry>][<field>]`,
 * `mapNames[<key>][<entry>][<field>]`), each switch true or false, an empty pick null; the server keeps the
 * map as sent.
 *
 * Each answer leads back to the plugin's page, keeping where it was opened from, as the query carries it
 * or, after the dialog, as the form carries it ({@see OpenedFrom::keptOrSent()}); a refusal comes back to it
 * named as this form's ({@see self::FORM}), with what was typed but a secret, the field marked.
 */
final readonly class ChangePluginSettings
{
    /** The form's name on its page. */
    public const string FORM = 'changePluginSettings';

    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenResponses  $responses  Settles the call.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenResponses $responses,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send the changed settings.
     *
     * @param  Request  $request  The form, with `settings[<key>]`, `drawn[<key>]`, for a secret to remove,
     *                            `clear[<key>]`, and where the page was opened from.
     * @param  string  $pluginId  The installed plugin's id.
     */
    public function __invoke(Request $request, string $pluginId): RedirectResponse|Response
    {
        $plugin = $this->api->readPlugin($pluginId);
        if (! $plugin instanceof Plugin) {
            return $this->responses->unreadable($plugin, 'readPlugin', 'Plugin');
        }
        $page = $this->urls->route('admin.plugins.show', ['pluginId' => $pluginId, ...OpenedFrom::keptOrSent($request)]);
        $typed = FormInput::named($request, 'settings');
        $cleared = array_keys(array_filter(FormInput::named($request, 'clear'), static fn (string $tick): bool => $tick === '1'));
        $changes = self::changes($plugin, $typed, FormInput::named($request, 'drawn'), $cleared);
        $picks = self::picks($plugin, $request->request->all());
        $etag = RecordTags::sent($request);
        $kept = ['settings' => self::withoutSecrets($plugin, $typed), RecordTags::FIELD => $etag ?? ''];
        if ($etag === null) {
            return $this->responses->untagged('changePluginSettings', $page, $kept, self::FORM);
        }
        if ($changes === [] && $picks === []) {
            return $this->outcome->done($request, $page, 'Nothing changed');
        }

        $changed = $this->api->changePluginSettings($pluginId, new ChangePluginSettingsRequest($changes === [] ? Omitted::Field : $changes, $picks === [] ? Omitted::Field : $picks), $etag);
        if (! $changed instanceof Refusal) {
            return $this->outcome->done($request, $page, 'Settings saved');
        }

        return $this->responses->settle(
            $changed,
            'changePluginSettings',
            $page,
            'Settings saved',
            new ReauthenticationFor(['pluginId' => $pluginId], $request),
            $kept,
            self::FORM,
        );
    }

    /**
     * The settings to send: each one the person changed from what the page drew, as the type its manifest
     * declares. The plugin as it stands gives which settings there are, their types and which are
     * secrets, and what a field is compared with only where the form drew it no value. A setting the site
     * decides, which the form does not offer, is never sent.
     *
     * @param  Plugin  $plugin  The plugin as it stands.
     * @param  array<string, string>  $typed  What was typed or chosen, by key.
     * @param  array<string, string>  $drawn  Each field's value as the page drew it, by key.
     * @param  list<string>  $cleared  The secrets whose "clear" tick was set.
     * @return array<string, string|int|float|bool|null>
     */
    public static function changes(Plugin $plugin, #[\SensitiveParameter] array $typed, array $drawn, array $cleared = []): array
    {
        $changes = [];
        foreach (PluginPage::settings($plugin)->settings ?? [] as $setting) {
            if (! $setting->changeable || in_array($setting->type, [PluginSettingType::Choice, PluginSettingType::ChoiceMap], true)) {
                continue;
            }
            $text = $typed[$setting->key] ?? null;
            $type = self::fieldType($setting);
            if ($setting->secret) {
                if (in_array($setting->key, $cleared, true) && $setting->isSet) {
                    $changes[$setting->key] = null;
                } elseif ($text !== null && $text !== '') {
                    $changes[$setting->key] = self::typedAs($type, $text);
                }

                continue;
            }
            if ($text === null || $text === ($drawn[$setting->key] ?? self::shown($setting->value))) {
                continue;
            }
            $changes[$setting->key] = self::typedAs($type, $text);
        }

        return $changes;
    }

    /**
     * The settings picked from the plugin's lists that the person changed from what the page drew, by key:
     * a pick as `{id, name}`, or null where it was cleared; a map of picks whole where any cell of it changed.
     *
     * @param  Plugin  $plugin  The plugin as it stands, which gives which settings there are and their types.
     * @param  array<array-key, mixed>  $sent  The form as it was sent.
     * @return array<string, array<string, mixed>|null>
     */
    public static function picks(Plugin $plugin, array $sent): array
    {
        $picks = [];
        foreach (PluginPage::settings($plugin)->settings ?? [] as $setting) {
            if (! $setting->changeable) {
                continue;
            }
            if ($setting->type === PluginSettingType::Choice) {
                $id = self::textAt($sent, ['picks', $setting->key]);
                if ($id === null || $id === (self::textAt($sent, ['drawnPicks', $setting->key]) ?? ($setting->choice->id ?? ''))) {
                    continue;
                }
                $picks[$setting->key] = $id === '' ? null : ['id' => $id, 'name' => self::nameOf(self::textAt($sent, ['pickNames', $setting->key]), $setting->choice, $id)];
            } elseif ($setting->type === PluginSettingType::ChoiceMap && is_array($sent['maps'][$setting->key] ?? null)) {
                $map = self::sentMap($setting, $sent);
                $drawn = self::textAt($sent, ['drawnMaps', $setting->key]) ?? self::mapKey(self::drawnMap($setting));
                if (self::mapKey($map['cells']) !== $drawn) {
                    $picks[$setting->key] = $map['value'];
                }
            }
        }

        return $picks;
    }

    /**
     * A map of picks as the page draws it: by entry and field, a pick's id, `1` or `0` for a switch, or
     * empty for none. A switch never set is drawn off.
     *
     * @param  PluginSetting  $setting  The map, as the plugin's answer gives it.
     * @return array<string, array<string, string>>
     */
    public static function drawnMap(PluginSetting $setting): array
    {
        $cells = [];
        foreach ($setting->entries as $entry) {
            foreach ($setting->fields as $field) {
                $pick = self::pickOf($setting, $entry->key, $field->key);
                $cells[$entry->key][$field->key] = $field->type === PluginSettingType::Boolean ? (($pick->on ?? false) ? '1' : '0') : ($pick->choice->id ?? '');
            }
        }

        return $cells;
    }

    /**
     * What an entry of a map holds for one field, as the plugin's answer gives it; null for nothing.
     *
     * @param  PluginSetting  $setting  The map.
     * @param  string  $entryKey  The entry's key.
     * @param  string  $fieldKey  The field's key.
     */
    public static function pickOf(PluginSetting $setting, string $entryKey, string $fieldKey): ?PluginSettingPick
    {
        foreach ($setting->entries as $entry) {
            if ($entry->key !== $entryKey) {
                continue;
            }
            foreach ($entry->picks as $pick) {
                if ($pick->field === $fieldKey) {
                    return $pick;
                }
            }
        }

        return null;
    }

    /**
     * A map's cells as one text, to compare what was sent with what was drawn.
     *
     * @param  array<string, array<string, string>>  $cells  The cells, by entry and field.
     */
    public static function mapKey(array $cells): string
    {
        return json_encode($cells, JSON_THROW_ON_ERROR);
    }

    /**
     * A map of picks as the form sent it: its cells, to compare with what was drawn, and its value as the
     * API takes it, every entry of the map with each of its fields.
     *
     * @param  PluginSetting  $setting  The map.
     * @param  array<array-key, mixed>  $sent  The form as it was sent.
     * @return array{cells: array<string, array<string, string>>, value: array<string, array<string, array{id: string, name: string}|bool|null>>}
     */
    private static function sentMap(PluginSetting $setting, array $sent): array
    {
        $cells = [];
        $value = [];
        foreach ($setting->entries as $entry) {
            foreach ($setting->fields as $field) {
                $text = self::textAt($sent, ['maps', $setting->key, $entry->key, $field->key]) ?? '';
                if ($field->type === PluginSettingType::Boolean) {
                    $cells[$entry->key][$field->key] = $text === '1' ? '1' : '0';
                    $value[$entry->key][$field->key] = $text === '1';

                    continue;
                }
                $cells[$entry->key][$field->key] = $text;
                $value[$entry->key][$field->key] = $text === '' ? null : ['id' => $text, 'name' => self::nameOf(self::textAt($sent, ['mapNames', $setting->key, $entry->key, $field->key]), self::pickOf($setting, $entry->key, $field->key)?->choice, $text)];
            }
        }

        return ['cells' => $cells, 'value' => $value];
    }

    /**
     * The name a pick is sent with: the one the picker shows, or the one it was drawn with where the
     * picker shows none and holds the same pick, or else its id.
     *
     * @param  ?string  $shown  What the picker's box shows.
     * @param  ?PluginSettingChoice  $drawn  The pick the page was drawn with.
     * @param  string  $id  The pick's id.
     */
    private static function nameOf(?string $shown, ?PluginSettingChoice $drawn, string $id): string
    {
        $shown = trim($shown ?? '');
        if ($shown !== '') {
            return $shown;
        }

        return $drawn !== null && $drawn->id === $id ? $drawn->name : $id;
    }

    /**
     * The text at a path of the form as it was sent; null where there is none.
     *
     * @param  array<array-key, mixed>  $sent  The form.
     * @param  list<string>  $path  The names, outermost first.
     */
    private static function textAt(array $sent, array $path): ?string
    {
        $at = $sent;
        foreach ($path as $name) {
            if (! is_array($at) || ! array_key_exists($name, $at)) {
                return null;
            }
            $at = $at[$name];
        }

        return is_string($at) ? $at : null;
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
     * @param  PluginSetting  $setting  The setting.
     */
    public static function fieldType(PluginSetting $setting): PluginSettingType
    {
        return $setting->type instanceof PluginSettingType ? $setting->type : PluginSettingType::Text;
    }

    /**
     * What was typed or chosen, as the type the manifest declares: text where it does not read as that
     * type, which the API then refuses in its own words; null for an emptied field, and for a yes or no
     * chosen as not set.
     *
     * @param  PluginSettingType  $type  The declared type.
     * @param  string  $text  What was typed, or `1`, `0` or empty for a yes or no.
     */
    private static function typedAs(PluginSettingType $type, #[\SensitiveParameter] string $text): string|int|float|bool|null
    {
        if ($text === '') {
            return null;
        }
        $wholeNumber = FormInput::wholeNumberOf($text);

        return match (true) {
            $type === PluginSettingType::Boolean && in_array($text, ['0', '1'], true) => $text === '1',
            $type === PluginSettingType::Integer && $wholeNumber !== null => $wholeNumber,
            $type === PluginSettingType::Number && $wholeNumber !== null => (float) $wholeNumber,
            $type === PluginSettingType::Number && is_numeric($text) && preg_match('/^-?[0-9]{19,}$/', $text) !== 1 => (float) $text,
            default => $text,
        };
    }

    /**
     * What was typed, without the secret settings, to fill the form again after a refusal.
     *
     * @param  Plugin  $plugin  The plugin.
     * @param  array<string, string>  $typed  What was typed.
     * @return array<string, string>
     */
    private static function withoutSecrets(Plugin $plugin, #[\SensitiveParameter] array $typed): array
    {
        foreach (PluginPage::settings($plugin)->settings ?? [] as $setting) {
            if ($setting->secret) {
                unset($typed[$setting->key]);
            }
        }

        return $typed;
    }
}
