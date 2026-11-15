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
 * `DELETE /admin/hardware/{hardwareId}`: retire a piece of hardware that is gone, so it works no more and
 * is kept on record only (`retireHardware`, docs/design.md D38). The server may ask the person to confirm
 * it is them.
 */
final readonly class RetireHardware
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  Back to the Hardware page, or on to the dialog.
     * @param  UrlGenerator  $urls  The Hardware page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * Retire it.
     *
     * @param  Request  $request  The form.
     * @param  string  $hardwareId  The piece's id.
     */
    public function __invoke(Request $request, string $hardwareId): RedirectResponse
    {
        $retired = $this->api->retireHardware($hardwareId);
        if ($retired instanceof Refusal) {
            return $this->answers->actionRefused($retired, 'retireHardware', ['hardwareId' => $hardwareId], $request);
        }

        return $this->answers->done($this->urls->route('admin.hardware.index'), $retired->name.' is retired. It works no more and stays on the list.');
    }
}
