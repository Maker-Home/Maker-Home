<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Imports;

use App\ApiClient\ApiClient;
use App\ApiClient\ImportRun;
use App\ApiClient\Omitted;
use App\ApiClient\StartImportRunRequest;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Starts an import run (docs/design.md MIG-2, MIG-3), by `startImportRun`. It is a dry run, which writes
 * nothing, unless the person chose a real run: a form that says neither leaves the choice out, and the
 * API's own default is a dry run. Started, the browser goes to the run's page.
 */
final readonly class StartImportRun
{
    /** The form's value for a run that writes. */
    public const string REAL_RUN = 'real';

    /** The form's value for a dry run. */
    public const string DRY_RUN = 'dryRun';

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
     * Start the run.
     *
     * @param  Request  $request  The form, with `providerId` and `mode`.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $mode = FormInput::sent($request, 'mode');
        $dryRun = match ($mode) {
            self::REAL_RUN => false,
            self::DRY_RUN => true,
            default => Omitted::Field,
        };
        $providerId = FormInput::sent($request, 'providerId') ?? '';
        $answer = $this->api->startImportRun(new StartImportRunRequest($providerId, $dryRun));
        if (! $answer instanceof ImportRun) {
            return $this->answers->settle($answer, 'startImportRun', $this->urls->route('admin.imports'), '', null, ['providerId' => $providerId]);
        }
        $this->feedback->done($answer->dryRun ? 'A dry run was started. It writes nothing.' : 'An import run was started.');

        return new RedirectResponse($this->urls->route('admin.imports.show', ['importRunId' => $answer->id]), 303);
    }
}
