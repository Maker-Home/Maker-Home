<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Readers;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/readers/{integrationKeyId}/demonstration`: take a reader out of its demonstration, so
 * its next check is decided again (`clearIntegrationKeyDemonstration`, docs/design.md R576, D240). It
 * asks the person for no proof.
 */
final readonly class EndDemonstration
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  Back to the readers.
     * @param  UrlGenerator  $urls  The Readers page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * End the demonstration.
     *
     * @param  Request  $request  The form.
     * @param  string  $integrationKeyId  The key's id.
     */
    public function __invoke(Request $request, string $integrationKeyId): RedirectResponse
    {
        $cleared = $this->api->clearIntegrationKeyDemonstration($integrationKeyId);
        if ($cleared instanceof Refusal) {
            return $this->answers->actionRefused($cleared, 'clearIntegrationKeyDemonstration', ['integrationKeyId' => $integrationKeyId], $request);
        }

        return $this->answers->done($this->urls->route('admin.readers.index'), $cleared->name.' is back in use. Its next scan is checked as usual.');
    }
}
