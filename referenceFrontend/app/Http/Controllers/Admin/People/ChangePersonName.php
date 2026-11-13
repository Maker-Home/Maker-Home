<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangePersonNameRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/name`: correct a person's name (docs/design.md MEM-1, changePersonName),
 * which only a role's permission allows; the API refuses it while the import source is in charge
 * (MIG-25).
 */
final readonly class ChangePersonName
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PersonPages  $pages  The person's page.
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
     * @param  Request  $request  The form's request.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $backTo = $this->pages->person($personId);
        $changed = $this->api->changePersonName($personId, new ChangePersonNameRequest((new PersonInput($request))->text('name')));
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changePersonName', 'name', $backTo);
        }

        return $this->outcome->done($request, $backTo, 'The name was changed.');
    }
}
