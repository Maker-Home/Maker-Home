<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Imports;

use App\ApiClient\ApiClient;
use App\ApiClient\ImportRun;
use App\ApiClient\StartImportRunRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Starts an import run of the source the address names (docs/design.md MIG-2, MIG-3, R575), by
 * `startImportRun`. `POST /admin/plugins/{pluginId}/runs` starts a dry run, which writes nothing, and
 * nothing the form sends makes it another; it is offered on the source's own page.
 * `POST /admin/plugins/{pluginId}/runs/real` starts the run that writes; it is offered only on a finished
 * dry run's page, behind a confirm that names the source and says it writes. Started, the browser goes
 * to the run's page; refused, back to the page the form came from, in the API's words. Each form sends
 * the idempotency key its page drew, so a second press is answered with the run the first started; the
 * key is kept after a sending whose outcome is not known and after the dialog that confirms it is the
 * person was cancelled ({@see IdempotencyKeys::forFormSentBack()}).
 */
final readonly class StartImportRun
{
    /** The dry run's form on the source's page, as its refusal and its key name it. */
    public const string FORM = 'startImportRun';

    /** The real run's form on a dry run's page, as its refusal and its key name it. */
    public const string REAL_FORM = 'startRealImportRun';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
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
        return $this->start($request, $pluginId, true, self::FORM, $this->urls->route('admin.plugins.show', ['pluginId' => $pluginId]));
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

        return $this->start($request, $pluginId, false, self::REAL_FORM, $back);
    }

    /**
     * Start a run of the source.
     *
     * @param  Request  $request  The form.
     * @param  string  $pluginId  The import source's id.
     * @param  bool  $dryRun  Whether it writes nothing.
     * @param  string  $form  The form's name on its page.
     * @param  string  $back  Where a refusal is shown.
     */
    private function start(Request $request, string $pluginId, bool $dryRun, string $form, string $back): RedirectResponse
    {
        $answer = $this->api->startImportRun(new StartImportRunRequest($pluginId, $dryRun), FormInput::text($request, IdempotencyKeys::FIELD));
        if (! $answer instanceof ImportRun) {
            return $this->outcome->refused($request, $answer, 'startImportRun', $form, $back);
        }

        return $this->outcome->done($request, $this->urls->route('admin.plugins.runs.show', ['pluginId' => $pluginId, 'importRunId' => $answer->id]), $answer->dryRun ? 'A dry run was started. It changes nothing.' : 'A real run was started. It saves what it finds.');
    }
}
