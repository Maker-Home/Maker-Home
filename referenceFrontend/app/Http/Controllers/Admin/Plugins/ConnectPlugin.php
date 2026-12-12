<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Plugins;

use App\ApiClient\ApiClient;
use App\ApiClient\ConnectPluginRequest;
use App\ApiClient\PluginConnectionStart;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\ReauthenticationFor;
use App\Support\Admin\RespondsWith;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/plugins/{pluginId}/connect`: Connect, on the page of a plugin that connects by OAuth
 * (docs/design.md INT-17, QBO-1, W-148), by `connectPlugin`, which asks for a recent reauthentication. It sends
 * the page that the company sends the admin back to, this frontend's {@see FinishPluginConnection}, as the
 * return address, and is given the company's address where the admin grants access. Every page's policy lets
 * a form lead only to this frontend, so the browser goes on to {@see ShowPluginConnecting}, which holds the
 * link to that address, kept for it alone. A refusal comes back to the plugin's page in the server's words.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class ConnectPlugin
{
    /** The form's name on the plugin's page. */
    public const string FORM = 'connectPlugin';

    /** The name the company's address is kept under for the next page. */
    public const string KEPT = 'pluginConnect';

    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenResponses  $answers  Settles a refusal.
     * @param  FormOutcome  $outcome  On to the next page, with the address kept for it.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenResponses $answers,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with where the page was opened from.
     * @param  string  $pluginId  The installed plugin's id.
     */
    public function __invoke(Request $request, string $pluginId): RedirectResponse
    {
        $page = $this->urls->route('admin.plugins.show', ['pluginId' => $pluginId, ...OpenedFrom::keptOrSent($request)]);
        $started = $this->api->connectPlugin($pluginId, new ConnectPluginRequest(self::returnAddress($this->urls, $pluginId)));
        if (! $started instanceof PluginConnectionStart) {
            return $this->answers->refused($started, 'connectPlugin', $page, new ReauthenticationFor(['pluginId' => $pluginId], $request), [], self::FORM);
        }
        $this->outcome->keep(self::KEPT, ['address' => $started->address, 'pluginId' => $pluginId]);

        return $this->outcome->to($this->urls->route('admin.plugins.connecting', ['pluginId' => $pluginId]));
    }

    /**
     * The page of this frontend the company sends the admin back to, which is registered at the company as
     * the app's redirect address: the same for the plugin every time, so it can be registered once.
     *
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  string  $pluginId  The installed plugin's id.
     */
    public static function returnAddress(UrlGenerator $urls, string $pluginId): string
    {
        return $urls->route('admin.plugins.connection', ['pluginId' => $pluginId]);
    }
}
