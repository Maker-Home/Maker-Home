<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Keys;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeIntegrationKeyRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/keys/{integrationKeyId}`: change a key's name and how often it is expected to call, or
 * that it is not (`changeIntegrationKey`, docs/design.md INT-14). A key's permissions are not changed: a
 * key with others is a new key.
 */
final readonly class ChangeIntegrationKey
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  Back to the key.
     * @param  UrlGenerator  $urls  The key's page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * Change the key.
     *
     * @param  Request  $request  The form.
     * @param  string  $integrationKeyId  The key's id.
     */
    public function __invoke(Request $request, string $integrationKeyId): RedirectResponse
    {
        $every = FormInput::wholeNumber($request, 'expectedEverySeconds');
        if ($every === false) {
            return $this->answers->back(new ShownRefusal('malformed', 'How often it calls is a number of seconds.', ['expectedEverySeconds' => 'Give a whole number of seconds, or leave it empty.']), $request);
        }
        $changed = $this->api->changeIntegrationKey($integrationKeyId, new ChangeIntegrationKeyRequest(FormInput::text($request, 'name'), $every));
        if ($changed instanceof Refusal) {
            return $this->answers->actionRefused($changed, 'changeIntegrationKey', ['integrationKeyId' => $integrationKeyId], $request);
        }

        return $this->answers->done($this->urls->route('admin.keys.show', ['integrationKeyId' => $integrationKeyId]), 'The key was changed.');
    }
}
