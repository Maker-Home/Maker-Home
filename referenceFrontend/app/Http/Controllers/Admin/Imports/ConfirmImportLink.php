<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Imports;

use App\ApiClient\ApiClient;
use App\ApiClient\ImportRun;
use App\ApiClient\Person;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/imports/{importRunId}/links/{personId}`: the confirm before a record a run could not place
 * is linked to a person by hand (docs/design.md MIG-25, R90). It names the person, by `readPerson`, with
 * their message address and sign-in address where the caller may see them, the source and the record's
 * reference, and says what the link does: the source is then in charge of the person's details at every
 * later run. Only the confirm's form sends the link ({@see LinkImportedRecord}), so nothing is sent before
 * the person is shown. A person the API does not give the caller is its refusal.
 */
final readonly class ConfirmImportLink
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenAnswers  $answers  A refused read as a page.
     * @param  AdminAnswers  $pages  The one refused page.
     * @param  CurrentPerson  $permissions  Whether to name the source.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenAnswers $answers,
        private AdminAnswers $pages,
        private CurrentPerson $permissions,
        private Factory $views,
    ) {}

    /**
     * The confirm.
     *
     * @param  Request  $request  The request, with `sourceReference` in its query.
     * @param  string  $importRunId  The run whose record is linked.
     * @param  string  $personId  The person it is to be linked to.
     */
    public function __invoke(Request $request, string $importRunId, string $personId): Response|RedirectResponse
    {
        $sourceReference = FormInput::query($request, 'sourceReference');
        if ($sourceReference === null) {
            return $this->pages->shownRefusedPage(new ShownRefusal('malformed', 'That link is incomplete. Go to the import run and choose the record from its list.'), 'Link a record');
        }
        $run = $this->api->readImportRun($importRunId);
        if (! $run instanceof ImportRun) {
            return $this->answers->unreadable($run, 'readImportRun', 'Link a record');
        }
        $person = $this->api->readPerson($personId);
        if (! $person instanceof Person) {
            return $this->answers->unreadable($person, 'readPerson', 'Link a record');
        }

        return new Response($this->views->make('admin.imports.confirmLink', [
            'run' => $run,
            'sourceName' => FindPersonToLink::sourceName($this->api, $this->permissions, $run),
            'sourceReference' => $sourceReference,
            'person' => $person,
        ])->render());
    }
}
