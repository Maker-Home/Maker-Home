<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Imports;

use App\ApiClient\ApiClient;
use App\ApiClient\ImportRun;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Brings one person up to date from the import source on the spot (docs/design.md MIG-29), by
 * `refreshPersonFromImport`, which starts a run for that person alone; the browser goes to its page.
 */
final readonly class RefreshPersonFromImport
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenAnswers  $answers  Settles a refusal.
     * @param  AdminFeedback  $feedback  What the run's page says.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenAnswers $answers,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * Start the refresh.
     *
     * @param  Request  $request  The form, with `personId`.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $personId = FormInput::sent($request, 'personId') ?? '';
        $answer = $this->api->refreshPersonFromImport($personId);
        if (! $answer instanceof ImportRun) {
            return $this->answers->settle($answer, 'refreshPersonFromImport', $this->urls->route('admin.imports'), '', null, ['personId' => $personId]);
        }
        $this->feedback->done('The person is being brought up to date from the import source.');

        return new RedirectResponse($this->urls->route('admin.imports.show', ['importRunId' => $answer->id]), 303);
    }
}
