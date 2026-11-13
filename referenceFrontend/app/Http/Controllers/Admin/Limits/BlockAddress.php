<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Limits;

use App\ApiClient\ApiClient;
use App\ApiClient\BlockAddressRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Moments;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/limits/blocked`: block an address or a range, until a time or until it is lifted
 * (`blockAddress`, docs/design.md SEC-7, SEC-29). The API refuses a range that holds the caller's own
 * address unless the form says to block it anyway, which a box on the form sends.
 */
final readonly class BlockAddress
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  Back to the blocked addresses.
     * @param  Moments  $moments  Reads the end in the organization's zone.
     * @param  UrlGenerator  $urls  The blocked addresses' page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private Moments $moments,
        private UrlGenerator $urls,
    ) {}

    /**
     * Block it.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $endsAt = $this->moments->fromField(FormInput::text($request, 'endsAt'));
        if ($endsAt === false) {
            return $this->answers->back(new ShownRefusal('malformed', 'The end is not a date and time.', ['endsAt' => 'Give a date and a time, or leave it empty.']), $request);
        }
        $blocked = $this->api->blockAddress(new BlockAddressRequest(
            FormInput::text($request, 'range'),
            FormInput::text($request, 'reason'),
            $endsAt ?? Omitted::Field,
            FormInput::ticked($request, 'confirmOwnAddress') ? true : Omitted::Field,
        ));
        if ($blocked instanceof Refusal) {
            return $this->answers->actionRefused($blocked, 'blockAddress', [], $request);
        }

        return $this->answers->done($this->urls->route('admin.limits.blocked'), 'The address is blocked. Every request from it is refused.');
    }
}
