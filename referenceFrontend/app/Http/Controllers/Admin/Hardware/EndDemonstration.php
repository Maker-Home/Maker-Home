<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/hardware/{hardwareId}/demonstration`: take a reader out of its demonstration, so
 * its next check is decided again (`clearHardwareDemonstration`, docs/design.md R576, D240). It
 * asks the person for no reauthentication.
 */
final readonly class EndDemonstration
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  Back to the hardware.
     * @param  UrlGenerator  $urls  The Hardware page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * End the demonstration.
     *
     * @param  Request  $request  The form.
     * @param  string  $hardwareId  The reader's id.
     */
    public function __invoke(Request $request, string $hardwareId): RedirectResponse
    {
        $cleared = $this->api->clearHardwareDemonstration($hardwareId);
        if ($cleared instanceof Refusal) {
            return $this->answers->actionRefused($cleared, 'clearHardwareDemonstration', ['hardwareId' => $hardwareId], $request);
        }

        return $this->answers->done($this->urls->route('admin.hardware.index'), $cleared->name.' is back in use. Its next scan is checked as usual.');
    }
}
