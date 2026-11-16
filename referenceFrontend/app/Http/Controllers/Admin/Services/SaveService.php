<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Services;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/services` and `PATCH /admin/services/{serviceId}`: add a service or change one
 * (docs/design.md SVC-1, SVC-3, createService, changeService), from its form ({@see ServiceInput}), and go
 * back to the list. A refusal goes back to the form in the API's words, with what was typed put back.
 */
final readonly class SaveService
{
    /** The form's name on its page. */
    public const string FORM = 'service';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The list and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form ({@see ServiceInput}).
     * @param  ?string  $serviceId  The service changed, from the path; null for a new one.
     */
    public function __invoke(Request $request, ?string $serviceId = null): RedirectResponse
    {
        $backTo = $serviceId === null ? $this->urls->route('admin.services.new') : $this->urls->route('admin.services.edit', ['serviceId' => $serviceId]);
        $operation = $serviceId === null ? 'createService' : 'changeService';
        $input = new ServiceInput($request);
        if ($serviceId === null) {
            $body = $input->toCreate();
            $saved = $body instanceof Refusal ? $body : $this->api->createService($body);
        } else {
            $body = $input->toChange();
            $saved = $body instanceof Refusal ? $body : $this->api->changeService($serviceId, $body);
        }
        if ($saved instanceof Refusal) {
            return $this->outcome->refused($request, $saved, $operation, self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.services.index'), $serviceId === null
            ? $saved->name.' was added.'.($saved->numbered ? ' Add its units next.' : '')
            : $saved->name.' was changed.');
    }
}
