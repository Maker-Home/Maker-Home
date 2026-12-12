<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Plugins;

use App\ApiClient\ApiClient;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\ReauthenticationFor;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/plugins/{pluginId}/disconnect`: Disconnect, on the page of a plugin that connects by OAuth
 * (docs/design.md INT-17), behind an "are you sure", by `disconnectPlugin` with the plugin's version tag as the
 * page read it. The server revokes the tokens at the company and forgets them. It leads back to the plugin's
 * page, keeping where it was opened from, which draws the connection again ({@see ShowPlugin::CONNECTION});
 * a refusal stands in the box, in the server's words.
 */
final readonly class DisconnectPlugin
{
    /** The form's name on the plugin's page. */
    public const string FORM = 'disconnectPlugin';

    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenResponses  $responses  Settles the call.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenResponses $responses,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with the record's tag and where the page was opened from.
     * @param  string  $pluginId  The installed plugin's id.
     */
    public function __invoke(Request $request, string $pluginId): RedirectResponse
    {
        $page = $this->urls->route('admin.plugins.show', ['pluginId' => $pluginId, ...OpenedFrom::keptOrSent($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->responses->untagged('disconnectPlugin', $page, [RecordTags::FIELD => ''], self::FORM);
        }

        return $this->responses->settleShown(
            $this->api->disconnectPlugin($pluginId, $etag),
            'disconnectPlugin',
            $page,
            ShowPlugin::CONNECTION,
            new ReauthenticationFor(['pluginId' => $pluginId], $request),
            [RecordTags::FIELD => $etag],
            self::FORM,
        );
    }
}
