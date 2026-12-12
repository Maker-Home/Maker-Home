<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Plugins;

use App\ApiClient\ApiClient;
use App\ApiClient\FinishPluginConnectionRequest;
use App\ApiClient\Plugin;
use App\ApiClient\RefusalCode;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\FormInput;
use App\Support\Admin\ReauthenticationFor;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `GET /admin/plugins/{pluginId}/connection`: the page the company sends the admin back to once they have
 * granted access, or refused it (docs/design.md INT-17, QBO-1, W-148). It is the address registered at the
 * company as the app's redirect address ({@see ConnectPlugin::returnUrl()}), so the company opens it by
 * GET, and it is the one page of the admin screens that writes when it is opened: it hands what came back,
 * the state, the code and every other field the company adds (a company id among them), to
 * `finishPluginConnection` with the admin's own sign-in, which checks the state against the plugin and the
 * admin, spends it, and keeps the tokens. It then leads to the plugin's page, which says the plugin is
 * connected or, in the server's words, why not: a state used, too old or of another admin is refused there,
 * and says to press Connect again. Where the server asks the admin to confirm it is them first, the dialog
 * does so and opens this page again with what came back. A return that carries no code, as where the admin refused access at the
 * company, calls nothing and says access was not given.
 */
final readonly class FinishPluginConnection
{
    /** The fields of the return that are not the company's own: the state and the code. */
    private const array OWN = ['state', 'code'];

    /** What the plugin's page says once it is connected. */
    public const string CONNECTED = 'Plugin connected';

    /** What the plugin's page says where the company sent no code. */
    public const string NOT_GRANTED = 'Access was not given. Press Connect to try again.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenResponses  $responses  Settles the call.
     * @param  FormOutcome  $outcome  Back to the plugin's page.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenResponses $responses,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Finish it.
     *
     * @param  Request  $request  The return, with `state`, `code` and the company's own fields in its query.
     * @param  string  $pluginId  The installed plugin's id.
     */
    public function __invoke(Request $request, string $pluginId): RedirectResponse
    {
        $page = $this->urls->route('admin.plugins.show', ['pluginId' => $pluginId]);
        $state = FormInput::query($request, 'state');
        $code = FormInput::query($request, 'code');
        if ($state === null || $code === null) {
            return $this->responses->back(new ShownRefusal(RefusalCode::ConnectionStateRefused->value, self::NOT_GRANTED), $page);
        }
        $fields = [];
        foreach ($request->query->all() as $field => $value) {
            if (is_string($value) && ! in_array($field, self::OWN, true)) {
                $fields[(string) $field] = $value;
            }
        }
        $finished = $this->api->finishPluginConnection($pluginId, new FinishPluginConnectionRequest($state, $code, $fields));
        if ($finished instanceof Plugin) {
            return $this->outcome->done($request, $page, self::CONNECTED);
        }

        return $this->responses->refused($finished, 'finishPluginConnection', $page, new ReauthenticationFor(['pluginId' => $pluginId], $request), [], null);
    }
}
