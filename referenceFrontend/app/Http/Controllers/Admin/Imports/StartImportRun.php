<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Imports;

use App\ApiClient\ApiClient;
use App\ApiClient\ImportRun;
use App\ApiClient\StartImportRunRequest;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\IntegrationScreenAnswers;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Starts an import run of the source the address names (docs/design.md MIG-2, MIG-3, R575), by
 * `startImportRun`. `POST /admin/plugins/{pluginId}/runs` starts a dry run, which writes nothing, and
 * nothing the form sends makes it another; it is offered on the source's own page.
 * `POST /admin/plugins/{pluginId}/runs/real` starts the run that writes; it is offered only on a finished
 * dry run's page, behind a confirm that names the source and says it writes. Started, the browser goes
 * to the run's page; refused, back to the page the form came from, in the API's words.
 */
final readonly class StartImportRun
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenAnswers  $answers  Settles a refusal.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenAnswers $answers,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Start a dry run.
     *
     * @param  Request  $request  The form.
     * @param  string  $pluginId  The import source's id.
     */
    public function __invoke(Request $request, string $pluginId): RedirectResponse
    {
        return $this->start($request, $pluginId, true, $this->urls->route('admin.plugins.show', ['pluginId' => $pluginId]));
    }

    /**
     * Start the run that writes, confirmed on a dry run's page.
     *
     * @param  Request  $request  The confirmed form.
     * @param  string  $pluginId  The import source's id.
     */
    public function real(Request $request, string $pluginId): RedirectResponse
    {
        $back = $this->urls->previous($this->urls->route('admin.plugins.show', ['pluginId' => $pluginId]));

        return $this->start($request, $pluginId, false, $back);
    }

    /**
     * Start a run of the source.
     *
     * @param  Request  $request  The form.
     * @param  string  $pluginId  The import source's id.
     * @param  bool  $dryRun  Whether it writes nothing.
     * @param  string  $back  Where a refusal is shown.
     */
    private function start(Request $request, string $pluginId, bool $dryRun, string $back): RedirectResponse
    {
        $answer = $this->api->startImportRun(new StartImportRunRequest($pluginId, $dryRun));
        if (! $answer instanceof ImportRun) {
            return $this->answers->settle($answer, 'startImportRun', $back, '', null, ['pluginId' => $pluginId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.plugins.runs.show', ['pluginId' => $pluginId, 'importRunId' => $answer->id]), $answer->dryRun ? 'A dry run was started. It changes nothing.' : 'A real run was started. It saves what it finds.');
    }
}
