<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Imports;

use App\ApiClient\ApiClient;
use App\ApiClient\ImportRun;
use App\ApiClient\StartImportRunRequest;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Starts an import run (docs/design.md MIG-2, MIG-3), by `startImportRun`. `POST /admin/imports` starts a
 * dry run, which writes nothing, and nothing the form sends makes it another. `POST /admin/imports/real`
 * starts the run that writes; it is offered only on a finished dry run's page, behind a confirm that
 * names the source and says it writes. Started, the browser goes to the run's page; refused, back to the
 * page the form came from, in the API's words.
 */
final readonly class StartImportRun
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
     * Start a dry run.
     *
     * @param  Request  $request  The form, with `providerId`.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        return $this->start($request, true, $this->urls->route('admin.imports'));
    }

    /**
     * Start the run that writes, confirmed on a dry run's page.
     *
     * @param  Request  $request  The confirmed form, with `providerId`.
     */
    public function real(Request $request): RedirectResponse
    {
        $back = $this->urls->previous($this->urls->route('admin.imports'));

        return $this->start($request, false, $back);
    }

    /**
     * Start a run of the source the form names.
     *
     * @param  Request  $request  The form.
     * @param  bool  $dryRun  Whether it writes nothing.
     * @param  string  $back  Where a refusal is shown.
     */
    private function start(Request $request, bool $dryRun, string $back): RedirectResponse
    {
        $providerId = FormInput::sent($request, 'providerId') ?? '';
        $answer = $this->api->startImportRun(new StartImportRunRequest($providerId, $dryRun));
        if (! $answer instanceof ImportRun) {
            return $this->answers->settle($answer, 'startImportRun', $back, '', null, ['providerId' => $providerId]);
        }
        $this->feedback->done($answer->dryRun ? 'A dry run was started. It writes nothing.' : 'An import run was started. It writes what it finds.');

        return new RedirectResponse($this->urls->route('admin.imports.show', ['importRunId' => $answer->id]), 303);
    }
}
