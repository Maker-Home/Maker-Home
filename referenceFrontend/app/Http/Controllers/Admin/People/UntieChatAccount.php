<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/chatAccounts/{pluginId}/removal`: untie a person from their account at
 * a chat transport (docs/design.md SLK-2), by `untieChatAccount`, behind a dialog on the Messages section of the person's page,
 * which the browser goes back to.
 * Messages no longer reach them there until an account is tied again or found by their email address.
 */
final readonly class UntieChatAccount
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PersonPages  $pages  The Messages section of the person's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private PersonPages $pages,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form.
     * @param  string  $personId  The person's id, from the path.
     * @param  string  $pluginId  The chat transport's id, from the path.
     */
    public function __invoke(Request $request, string $personId, string $pluginId): RedirectResponse
    {
        $backTo = $this->pages->messages($personId, OpenedFrom::keptOrSent($request));
        $untied = $this->api->untieChatAccount($personId, $pluginId);
        if ($untied instanceof Refusal) {
            return $this->outcome->refused($request, $untied, 'untieChatAccount', 'chatAccount', $backTo);
        }

        return $this->outcome->done($request, $backTo, 'The chat account was unlinked.');
    }
}
