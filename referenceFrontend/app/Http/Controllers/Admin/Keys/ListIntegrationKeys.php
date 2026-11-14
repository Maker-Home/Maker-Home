<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Keys;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/keys`: the integration keys, a page at a time, with when each last called and whether one
 * expected to call has gone quiet (docs/design.md API-22, INT-14), filtered as `listIntegrationKeys`
 * filters: quiet or not, revoked or not, reading personal data or not, outlived its maker or not; each
 * key with how it stands (`state`).
 */
final readonly class ListIntegrationKeys
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $quiet = FormInput::yesOrNo($request, 'quiet');
        $revoked = FormInput::yesOrNo($request, 'revoked');
        $readsPersonalData = FormInput::yesOrNo($request, 'readsPersonalData');
        $outlivesMaker = FormInput::yesOrNo($request, 'outlivesMaker');
        $keys = $this->api->listIntegrationKeys($quiet, $revoked, $readsPersonalData, $outlivesMaker, FormInput::query($request, 'cursor'));
        if ($keys instanceof Refusal) {
            return $this->answers->refusedPage($keys, 'listIntegrationKeys', 'Integration keys');
        }

        return new Response($this->views->make('admin.keys.index', [
            'keys' => $keys,
            'quiet' => $quiet,
            'revoked' => $revoked,
            'readsPersonalData' => $readsPersonalData,
            'outlivesMaker' => $outlivesMaker,
        ])->render());
    }
}
