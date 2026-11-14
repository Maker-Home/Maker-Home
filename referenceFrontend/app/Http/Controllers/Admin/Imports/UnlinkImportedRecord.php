<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Imports;

use App\ApiClient\ApiClient;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\ProofFor;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/imports/{importRunId}/links/{personId}`: undo a link made by mistake (docs/design.md
 * MIG-25), by `unlinkImportedRecord`, from the row of the record linked by hand on the run's page, behind
 * a confirm that says what follows: the person's details stay as they stand, the source is no longer in
 * charge of them, and the record waits to be linked again by hand. The operation asks for a fresh proof
 * each time, for that person. Done or refused, the browser goes back to the run's page, a refusal in the
 * API's words.
 */
final readonly class UnlinkImportedRecord
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenAnswers  $answers  Settles the call, round the sign-in pages for a proof.
     * @param  UrlGenerator  $urls  The run's page.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * Undo the link.
     *
     * @param  Request  $request  The confirmed form: `providerId`, the source whose link is undone.
     * @param  string  $importRunId  The run whose page the record is on.
     * @param  string  $personId  The person the record is linked to.
     */
    public function __invoke(Request $request, string $importRunId, string $personId): RedirectResponse
    {
        $providerId = FormInput::sent($request, 'providerId') ?? '';

        return $this->answers->settle(
            $this->api->unlinkImportedRecord($personId, $providerId),
            'unlinkImportedRecord',
            $this->urls->route('admin.imports.show', ['importRunId' => $importRunId]),
            'The link was undone. The person\'s details stay as they are, and the source is no longer in charge of them.',
            new ProofFor(['personId' => $personId, 'providerId' => $providerId], $request),
        );
    }
}
