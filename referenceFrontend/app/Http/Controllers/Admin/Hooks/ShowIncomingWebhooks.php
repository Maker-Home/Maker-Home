<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\ApiClient\IncomingWebhookList;
use App\ApiClient\IncomingWebhookState;
use App\ApiClient\PermissionKey;
use App\ApiClient\Plugin;
use App\ApiClient\PluginList;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\PluginPage;
use App\Support\Admin\ReauthenticationFor;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The log of incoming webhooks (docs/design.md OPS-13, INT-9, ADM-5), by `listIncomingWebhooks`: every
 * call a plugin's outside system made and where its processing stands, filtered by plugin and state
 * as the operation takes them, a page at a time. The operation asks for a recent reauthentication.
 *
 * The plugins are offered by name, by `listPlugins`, where the person may list them: those that
 * receive calls, and a plugin is named so in the list too; otherwise the plugin is typed by its id,
 * which its own page shows. A filter the API refuses keeps the form on the page with the field marked,
 * in the API's words. The page says how many of the calls it is filtered to wait for a sender that could
 * not be asked, and since when: such a call waits to be asked again, and an admin may give it up.
 */
final readonly class ShowIncomingWebhooks
{
    /** The most plugins offered: more than any installation has. */
    private const int MOST_PLUGINS = 200;

    /** The fields of the filter form, as the operation names them. */
    private const array FILTERS = ['pluginId', 'state'];

    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenAnswers  $answers  A refused read as a page, or the reauthentication.
     * @param  RefusalsForPeople  $refusals  A refused filter as the form shows it.
     * @param  CurrentPerson  $permissions  Whether the plugins can be listed.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private Factory $views,
        private IntegrationScreenAnswers $answers,
        private RefusalsForPeople $refusals,
        private CurrentPerson $permissions,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with `pluginId`, `state` and `cursor` in its query.
     */
    public function __invoke(Request $request): View|Response|RedirectResponse
    {
        $pluginId = FormInput::query($request, 'pluginId');
        $state = IncomingWebhookState::tryFrom(FormInput::query($request, 'state') ?? '');
        $filters = array_filter(['pluginId' => $pluginId, 'state' => $state?->value]);
        $answer = $this->api->listIncomingWebhooks($pluginId, $state, FormInput::query($request, 'cursor'));
        $filterRefusal = $answer instanceof Refusal && self::refusesAFilter($answer) ? $this->refusals->forPerson($answer, 'listIncomingWebhooks') : null;
        if (! $answer instanceof IncomingWebhookList && $filterRefusal === null) {
            return $this->answers->unreadable($answer, 'listIncomingWebhooks', 'Incoming webhooks', new ReauthenticationFor([], $request));
        }
        $plugins = $this->permissions->holds(PermissionKey::SystemPluginView) ? $this->api->listPlugins(null, null, null, self::MOST_PLUGINS) : null;
        $names = [];
        foreach ($plugins instanceof PluginList ? $plugins->items : [] as $plugin) {
            $names[$plugin->id] = $plugin->name;
        }

        $page = $this->views->make('admin.hooks.incoming', [
            'calls' => $answer instanceof IncomingWebhookList ? $answer->items : [],
            'waitingForSender' => $answer instanceof IncomingWebhookList ? $answer->waitingForSender : 0,
            'waitingForSenderSince' => $answer instanceof IncomingWebhookList ? $answer->waitingForSenderSince : null,
            'pluginId' => $pluginId,
            'state' => $state,
            'plugins' => $plugins instanceof PluginList ? array_values(array_filter($plugins->items, static fn (Plugin $plugin): bool => PluginPage::settings($plugin)?->incomingWebhookAddress !== null)) : null,
            'names' => $names,
            'filterRefusal' => $filterRefusal,
            'firstPage' => $this->urls->route('admin.incomingWebhooks', $filters),
            'nextPage' => $answer instanceof IncomingWebhookList && $answer->nextCursor !== null ? $this->urls->route('admin.incomingWebhooks', [...$filters, 'cursor' => $answer->nextCursor]) : null,
        ]);

        return $filterRefusal === null ? $page : new Response($page->render(), AdminAnswers::statusOf($filterRefusal));
    }

    /**
     * Whether the API refused the list for a filter the form sent, which the form can mark.
     *
     * @param  Refusal  $refusal  The API's refusal.
     */
    private static function refusesAFilter(Refusal $refusal): bool
    {
        return $refusal->error->code === RefusalCode::Malformed->value
            && array_intersect(array_map('strval', array_keys($refusal->error->fields)), self::FILTERS) !== [];
    }
}
