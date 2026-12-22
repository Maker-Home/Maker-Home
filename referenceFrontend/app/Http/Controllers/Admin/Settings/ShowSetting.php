<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Settings;

use App\ApiClient\ApiPool;
use App\ApiClient\Capability;
use App\ApiClient\Refusal;
use App\ApiClient\Setting;
use App\ApiClient\SettingType;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\SettingReferences;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SettingItems;
use App\Support\Admin\SettingRows;
use App\Support\Admin\SettingWords;
use App\Support\Admin\SeveralCallSave;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/settings/{settingKey}`: one system setting's page, which is its form (readSetting,
 * docs/design.md OPS-16, SEC-4, ADM-1, D317), under its head. Opened from the list of settings, whose address
 * its link carries ({@see SettingList}), it steps through that list (readSettingNeighbors); opened from another
 * page of the admin screens, Back alone leads there ({@see OpenedFrom}); opened any other way, Back alone leads
 * to Settings.
 *
 * Its one section holds the form the head's Save sends ({@see ChangeSetting}), shaped by the type the setting
 * is declared with and never by the value it holds now, so a secret whole number is still sent as a number; a
 * structured setting whose value is a list of objects of named fields is drawn as rows ({@see SettingRows}), and
 * one whose value is a list of plain values as a table of rows, a value to a row ({@see SettingItems}). A text
 * setting whose value is a plugin's id offers the plugins of its capability in a select (listPlugins), and
 * one whose value is a destination the destinations the transport its transport setting names lists
 * (readSetting, listDestinations), each with None, and the value now where it is not among them; where the
 * person may not read them it is a line of text. The value now is shown as the plugin's or the
 * destination's name where the person may read it ({@see SettingReferences}). It
 * has two groups: the whole value, which replaces it (setSetting), and, for a structured setting that holds
 * named values, the entries to change, part by part (changeSetting). A setting kept by key draws the entries
 * alone. Save sends the whole value first, then the entries, each only where something was typed for it. A
 * secret's value is never shown: only whether it is set, and its field is always drawn empty. The setting's
 * declared default is shown beside its value, and again in the confirm that puts it back (R133), and what it
 * is stands under the form as text: when it last changed, the type of its value and its key. A setting that
 * names the transport a channel is sent by says which plugin sends the channel, or that none does and nothing
 * is sent on it until one is on (readOrganization, NTF-6).
 *
 * More holds History, the setting's entries in the audit trail, found by its key (AUD-7); Make secret, for text
 * that is not secret, behind a confirm with a form of its own, which saves the value typed into it as a secret
 * ({@see MakeSettingSecret}); and Reset to
 * default where the setting is set and not kept by key (clearSetting, R133), behind a confirm, which acts in
 * place and redraws the head and the form ({@see self::DETAILS}). Each change asks for a reauthentication each
 * time, which the API says when it is sent. A person who may read settings and not change them is drawn Save,
 * Make secret, Reset to default and the fields of each group disabled, with the kit's words
 * (docs/codingStandards.md, Pages).
 */
final readonly class ShowSetting
{
    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'settingForm';

    /** The head of the page, a part of it. */
    public const string HEAD = 'settingHead';

    /** The part that holds the form. */
    public const string FORM_PART = 'settingValue';

    /**
     * The parts Save, Discard, Make secret and Reset to default redraw (public/assets/parts.js): the head, with
     * Reset where the setting is set, and the part that holds the form, drawn again from the setting as it
     * stands with its new version tag; where it holds changes not saved, the page asks first.
     */
    public const string DETAILS = self::HEAD.' '.self::FORM_PART;

    /** What Back says where the page was not opened from the list. */
    public const string BACK_TO = 'Settings';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  AdminFeedback  $feedback  Whether a later call of the last save was refused after an earlier one saved.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list of settings, which Back leads to.
     * @param  Factory  $views  Blade.
     * @param  OrganizationTime  $organization  The organization, which names the transport each channel is sent by.
     * @param  SettingReferences  $references  The plugins and destinations a value can name.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminResponses $responses,
        private AdminFeedback $feedback,
        private CurrentPerson $access,
        private Stepping $stepping,
        private UrlGenerator $urls,
        private Factory $views,
        private OrganizationTime $organization,
        private SettingReferences $references,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with where the page was opened from and what the last sending of the form left.
     * @param  string  $settingKey  The setting's key, from the path.
     */
    public function __invoke(Request $request, string $settingKey): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $setting = $this->pool->readSetting($settingKey)->answer();
        if ($setting instanceof Refusal) {
            return $this->responses->refusedPage($setting, 'readSetting', self::BACK_TO);
        }
        $type = self::typeOf($setting);
        $wholeValue = ! $setting->keyed;
        $entries = $setting->keyed || ($type === SettingType::Structured && $setting->value instanceof \stdClass);
        $rowsShape = $type === SettingType::Structured && ! $setting->secret ? SettingRows::of($setting->key) : null;
        [$plugins, $destinations] = $this->named($setting);
        $maySet = $this->access->mayCall('setSetting');
        $mayChange = $this->access->mayCall('changeSetting');

        return new Response($this->views->make('admin.settings.show', [
            'settingKey' => $setting->key,
            'setting' => $setting,
            'type' => $type,
            'rowsShape' => $rowsShape,
            'itemsShape' => $rowsShape === null && $type === SettingType::Structured && ! $setting->secret && ! $setting->keyed ? SettingItems::of($setting->itemType) : null,
            'pluginChoices' => $setting->secret || $plugins === null ? null : self::choices(array_map(static fn (array $plugin): string => $plugin['name'], $plugins), $setting),
            'destinationChoices' => $setting->secret || $destinations === null ? null : self::choices($destinations, $setting),
            'shownAs' => SettingReferences::shownAs($setting, $plugins, $destinations),
            'current' => self::currentText($setting),
            'transport' => SettingWords::transport($setting->key, $this->organization->organization()),
            'wholeValue' => $wholeValue,
            'entries' => $entries,
            'setOpen' => $maySet,
            'patchOpen' => $mayChange,
            'saveWhyOff' => ($wholeValue && $maySet) || ($entries && $mayChange) ? null : NoPermission::WORDS,
            'faults' => FormFaults::fromSession($request->session()),
            'etag' => RecordTags::forForm($request, ChangeSetting::FORM, $setting->etag),
            'othersSaved' => SeveralCallSave::othersSaved($this->feedback),
            // The neighbors are read once the setting is given, and only where the list of settings opened it.
            'steps' => $this->stepping->steps($request, SettingList::ROUTE, SettingList::OPERATION, $setting->key, 'admin.settings.show', 'settingKey')
                ?? OpenedFrom::backAlone($request, $this->urls->route(SettingList::ROUTE), self::BACK_TO),
            'kept' => OpenedFrom::kept($request),
        ])->render());
    }

    /**
     * The plugins a setting whose value is a plugin's id may name, and the destinations listed at the
     * transport a setting whose value is a destination is at; each null where the setting names neither,
     * or the person may not read them.
     *
     * @param  Setting  $setting  The setting.
     * @return array{0: ?array<string, array{name: string, capability: Capability|string|null}>, 1: ?array<string, string>}
     */
    private function named(Setting $setting): array
    {
        if ($setting->pluginCapability !== null) {
            return [$this->references->plugins($setting->pluginCapability instanceof Capability ? $setting->pluginCapability : null), null];
        }
        if ($setting->transportSetting === null) {
            return [null, null];
        }
        $transport = $this->pool->readSetting($setting->transportSetting)->answer();

        return [null, $transport instanceof Setting && is_string($transport->value) ? $this->references->destinations($transport->value) : null];
    }

    /**
     * The choices of a select of names: None first, then each by its id, and the value now, as it is,
     * where it is not among them.
     *
     * @param  array<string, string>  $names  Each choice's name, by its id.
     * @param  Setting  $setting  The setting, whose value is one of the ids or empty.
     * @return array<string, string>
     */
    private static function choices(array $names, Setting $setting): array
    {
        $choices = ['' => 'None', ...$names];
        $value = is_string($setting->value) ? $setting->value : '';
        if ($value !== '' && ! isset($choices[$value])) {
            $choices[$value] = $value;
        }

        return $choices;
    }

    /**
     * The type the setting's field takes: the one it is declared with, or text for a type this client
     * does not know, which a newer server may send.
     *
     * @param  Setting  $setting  The setting.
     */
    private static function typeOf(Setting $setting): SettingType
    {
        return $setting->type instanceof SettingType ? $setting->type : SettingType::Text;
    }

    /**
     * The value the field starts with: nothing for a secret, the JSON of a structured value, and the
     * value as text for any other.
     *
     * @param  Setting  $setting  The setting.
     */
    private static function currentText(Setting $setting): string
    {
        $value = $setting->value;

        return match (true) {
            $setting->secret, $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_array($value), $value instanceof \stdClass => (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
            default => (string) $value,
        };
    }
}
