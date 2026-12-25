<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Imports;

use App\ApiClient\ApiClient;
use App\ApiClient\ImportRun;
use App\ApiClient\Person;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/plugins/{pluginId}/runs/{importRunId}/links/{personId}`: the confirm before a record a run could not place
 * is linked to a person by hand (MIG-3, MIG-25).
 *
 * It names the person, with their message address and sign-in address where the caller may see them, the
 * source and the record's reference, and says what the link does: the source is then in charge of the
 * person's details at every later run. Only the confirm's form sends the link, so nothing is sent before
 * the person is shown. A person the API does not give the caller is its refusal. The form carries an
 * idempotency key, so a second press links the record once (API-4).
 */
final readonly class ConfirmImportLink
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenResponses  $responses  A refused read as a page.
     * @param  AdminResponses  $pages  The one refused page.
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenResponses $responses,
        private AdminResponses $pages,
        private Factory $views,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The confirm.
     *
     * @param  Request  $request  The request, with `sourceReference` in its query.
     * @param  string  $pluginId  The import source's id.
     * @param  string  $importRunId  The run whose record is linked.
     * @param  string  $personId  The person it is to be linked to.
     */
    public function __invoke(Request $request, string $pluginId, string $importRunId, string $personId): Response|RedirectResponse
    {
        $sourceReference = FormInput::query($request, 'sourceReference');
        if ($sourceReference === null) {
            return $this->pages->shownRefusedPage(new ShownRefusal('invalidArgument', 'That link is incomplete. Go to the import run and choose the record from its list.'), 'Link a record');
        }
        $run = $this->api->readImportRun($importRunId);
        if (! $run instanceof ImportRun) {
            return $this->responses->unreadable($run, 'readImportRun', 'Link a record');
        }
        $person = $this->api->readPerson($personId);
        if (! $person instanceof Person) {
            return $this->responses->unreadable($person, 'readPerson', 'Link a record');
        }

        return new Response($this->views->make('admin.imports.confirmLink', [
            'run' => $run,
            'sourceName' => FindPersonToLink::sourceName($this->api, $run),
            'sourceReference' => $sourceReference,
            'person' => $person,
            'idempotencyKey' => $this->keys->forForm($request, null),
        ])->render());
    }
}
