<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Notifications;

use App\ApiClient\ApiClient;
use App\ApiClient\RefusalCode;
use App\ApiClient\SendNotificationTestRequest;
use App\ApiClient\WordingVersion;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\NotificationVersions;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Sends one version of a notification to the person themselves, and to nobody else (docs/design.md NTF-1,
 * MSG-8, D201), by `sendNotificationTest`, with the idempotency key the page drew. The API sends it by a
 * channel of the notification that carries the version. A test that could not be sent is the API's
 * refusal, and is never said to be sent.
 */
final readonly class SendNotificationTest
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenAnswers  $answers  Settles the call.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send the test.
     *
     * @param  Request  $request  The form, with `version` and `idempotencyKey`.
     * @param  string  $notificationKey  The notification's key in the catalogue.
     */
    public function __invoke(Request $request, string $notificationKey): RedirectResponse
    {
        $page = $this->urls->route('admin.notifications.show', ['notificationKey' => $notificationKey]);
        $version = WordingVersion::tryFrom(FormInput::sent($request, 'version') ?? '');
        if ($version === null) {
            return $this->answers->back(new ShownRefusal(RefusalCode::Malformed->value, 'Choose the version to send yourself a test of.'), $page);
        }

        return $this->answers->settle(
            $this->api->sendNotificationTest($notificationKey, new SendNotificationTestRequest($version), FormInput::filled($request, 'idempotencyKey')),
            'sendNotificationTest',
            $page,
            'A test of the '.mb_strtolower(NotificationVersions::name($version)).' was sent to you alone. It is marked as a test.',
        );
    }
}
