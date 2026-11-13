<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Keys;

use App\ApiClient\ApiClient;
use App\ApiClient\MakeIntegrationKeyRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Moments;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/keys`: make an integration key (`makeIntegrationKey`, docs/design.md API-22, PRM-12),
 * which asks for a fresh proof each time. The key is shown on the page that answers this request and on
 * no other: it is never put in the session, a log line or a later page, and the page is not stored
 * along the way.
 */
final readonly class MakeIntegrationKey
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  Back to the form.
     * @param  Moments  $moments  Reads the end in the organization's zone.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private Moments $moments,
        private Factory $views,
    ) {}

    /**
     * Make the key and show it, once.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $endsAt = $this->moments->fromField(FormInput::text($request, 'endsAt'));
        if ($endsAt === false) {
            return $this->answers->back(new ShownRefusal('malformed', 'The end is not a date and time.', ['endsAt' => 'Give a date and a time, or leave it empty.']), $request);
        }
        $every = FormInput::wholeNumber($request, 'expectedEverySeconds');
        if ($every === false) {
            return $this->answers->back(new ShownRefusal('malformed', 'How often it calls is a number of seconds.', ['expectedEverySeconds' => 'Give a whole number of seconds, or leave it empty.']), $request);
        }
        $made = $this->api->makeIntegrationKey(new MakeIntegrationKeyRequest(
            FormInput::text($request, 'name'),
            FormInput::values($request, 'permissions'),
            $endsAt ?? Omitted::Field,
            $every ?? Omitted::Field,
        ));
        if ($made instanceof Refusal) {
            return $this->answers->actionRefused($made, 'makeIntegrationKey', [], $request);
        }

        return new Response($this->views->make('admin.keys.made', ['made' => $made, 'heading' => 'The key was made'])->render(), 201);
    }
}
