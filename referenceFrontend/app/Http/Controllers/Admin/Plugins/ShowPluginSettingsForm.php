<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Plugins;

use App\ApiClient\ApiClient;
use App\ApiClient\Plugin;
use App\ApiClient\PluginSetting;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\PluginPage;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `GET /admin/plugins/{pluginId}/settings/edit`: the one form that changes a plugin's settings and keys
 * (docs/design.md R575, readPlugin), which Edit on the plugin's page ({@see ShowPlugin}) opens, saved by
 * {@see ChangePluginSettings}. Where no setting is a key it is a form's own page that opens in a modal;
 * where one is, the form holds a password field, which the script that sends a modal's form never sends,
 * so it is a page of its own (docs/codingStandards.md, Pages). A plugin whose answer gives no settings
 * sends the browser back to its page.
 */
final readonly class ShowPluginSettingsForm
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenAnswers  $answers  The page for a plugin that cannot be read.
     * @param  AdminFeedback  $feedback  The form's refusal, drawn again with it.
     * @param  UrlGenerator  $urls  The plugin's page.
     */
    public function __construct(
        private ApiClient $api,
        private Factory $views,
        private IntegrationScreenAnswers $answers,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * The one form that changes the plugin's settings and keys, which Edit opens: in a modal where no
     * setting is a key, and as a page of its own where one is, since its form then holds a password field.
     *
     * @param  string  $pluginId  The plugin's id, from the path.
     */
    public function __invoke(string $pluginId): View|Response|RedirectResponse
    {
        $plugin = $this->api->readPlugin($pluginId);
        if (! $plugin instanceof Plugin) {
            return $this->answers->unreadable($plugin, 'readPlugin', 'Plugin');
        }
        $settings = PluginPage::settings($plugin);
        if ($settings === null) {
            return new RedirectResponse($this->urls->route('admin.plugins.show', ['pluginId' => $pluginId]), 303);
        }
        $changeable = array_values(array_filter($settings->settings, static fn (PluginSetting $setting): bool => $setting->changeable));

        return $this->views->make('admin.plugins.settingsEdit', [
            'plugin' => $plugin,
            'changeable' => $changeable,
            'holdsSecret' => array_any($changeable, static fn (PluginSetting $setting): bool => $setting->secret),
            'refusal' => $this->feedback->refusal(),
        ]);
    }
}
