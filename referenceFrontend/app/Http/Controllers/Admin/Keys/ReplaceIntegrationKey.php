<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Keys;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\ReplaceIntegrationKeyRequest;
use App\Services\Admin\AdminResponses;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/keys/{integrationKeyId}/replacements`: give a key a new value, the old one stopping at
 * once (`replaceIntegrationKey`, docs/design.md API-22, PRM-12), which asks for a reauthentication each time.
 * The new value is shown on the page that answers this request and on no other.
 */
final readonly class ReplaceIntegrationKey
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminResponses  $responses  Back to the key.
     * @param  UrlGenerator  $urls  The page the form is on.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminResponses $responses,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * Replace the key and show the new value, once.
     *
     * @param  Request  $request  The form.
     * @param  string  $integrationKeyId  The key's id.
     */
    public function __invoke(Request $request, string $integrationKeyId): RedirectResponse|Response
    {
        $backTo = $this->urls->route('admin.keys.show', ['integrationKeyId' => $integrationKeyId, ...OpenedFrom::keptOrSent($request)]);
        $made = $this->api->replaceIntegrationKey($integrationKeyId, new ReplaceIntegrationKeyRequest);
        if ($made instanceof Refusal) {
            return $this->responses->actionRefused($made, 'replaceIntegrationKey', ['integrationKeyId' => $integrationKeyId], $request, $backTo);
        }

        return new Response($this->views->make('admin.keys.made', ['made' => $made, 'heading' => 'The key was replaced', 'fromHardware' => null, 'again' => 'Don\'t reload this page: that can replace the key again, and this one would stop working.'])->render(), 201);
    }
}
