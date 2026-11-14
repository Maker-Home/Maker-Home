<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Keys;

use App\ApiClient\ApiClient;
use App\ApiClient\Person;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/keys/{integrationKeyId}`: one integration key (docs/design.md API-22, INT-14): what it
 * holds, when it last called, the form that changes its name and how often it is expected to call, and
 * revoking and replacing it. Its value is never here: it was shown once, when it was made. Its maker,
 * whose powers a key given chosen permissions shares (R71), is named where the API lets the caller read
 * the person, and otherwise shown as someone the caller may not see. A key's end is set when it is made:
 * the page says so beside it (R131).
 */
final readonly class ShowIntegrationKey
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
     * @param  string  $integrationKeyId  The key's id.
     */
    public function __invoke(string $integrationKeyId): Response
    {
        $key = $this->api->readIntegrationKey($integrationKeyId);
        if ($key instanceof Refusal) {
            return $this->answers->refusedPage($key, 'readIntegrationKey', 'Integration key');
        }

        try {
            $maker = $this->api->readPerson($key->madeByPersonId);
        } catch (UnexpectedAnswer) {
            $maker = null;
        }

        return new Response($this->views->make('admin.keys.show', ['key' => $key, 'maker' => $maker instanceof Person ? $maker : null])->render());
    }
}
