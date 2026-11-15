<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Readers;

use App\ApiClient\ApiClient;
use App\ApiClient\IntegrationKeyState;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\ReaderDemonstrations;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `GET /admin/readers/{integrationKeyId}/demonstration`: the form that puts a reader in a demonstration
 * (docs/design.md R576, D240), a form's own page that the Readers page opens in a modal. It offers the
 * reference reader's demonstrations ({@see ReaderDemonstrations}) and a field for another name, and an
 * end that may be left empty. A key that is not working is not changed: the browser is sent to the
 * Readers page.
 */
final readonly class ShowStartDemonstration
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  UrlGenerator  $urls  The Readers page.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The form, or the Readers page for a key that no longer works.
     *
     * @param  string  $integrationKeyId  The key's id.
     */
    public function __invoke(string $integrationKeyId): Response|RedirectResponse
    {
        $key = $this->api->readIntegrationKey($integrationKeyId);
        if ($key instanceof Refusal) {
            return $this->answers->refusedPage($key, 'readIntegrationKey', 'Start a demonstration');
        }
        if ($key->state !== IntegrationKeyState::Working) {
            return new RedirectResponse($this->urls->route('admin.readers.index'), 303);
        }

        return new Response($this->views->make('admin.readers.demonstration', ['key' => $key, 'suggested' => ReaderDemonstrations::SUGGESTED])->render());
    }
}
