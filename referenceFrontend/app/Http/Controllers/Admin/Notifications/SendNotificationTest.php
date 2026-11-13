<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Notifications;

use App\ApiClient\ApiClient;
use App\ApiClient\Channel;
use App\ApiClient\RefusalCode;
use App\ApiClient\SendNotificationTestRequest;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\IntegrationWords;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Sends a notification to the person themselves, and to nobody else, on one channel (docs/design.md
 * NTF-1, MSG-8), by `sendNotificationTest`, with the idempotency key the page drew. A test that could
 * not be sent is the API's refusal, and is never said to be sent.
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
     * @param  Request  $request  The form, with `channel` and `idempotencyKey`.
     * @param  string  $notificationKey  The notification's key in the catalogue.
     */
    public function __invoke(Request $request, string $notificationKey): RedirectResponse
    {
        $page = $this->urls->route('admin.notifications.show', ['notificationKey' => $notificationKey]);
        $channel = Channel::tryFrom(FormInput::sent($request, 'channel') ?? '');
        if ($channel === null) {
            return $this->answers->back(new ShownRefusal(RefusalCode::Malformed->value, 'Choose the channel to send the test by.'), $page);
        }

        return $this->answers->settle(
            $this->api->sendNotificationTest($notificationKey, new SendNotificationTestRequest($channel), FormInput::filled($request, 'idempotencyKey')),
            'sendNotificationTest',
            $page,
            'A test was sent to you alone, by '.mb_strtolower(IntegrationWords::channel($channel)).'. It is marked as a test.',
        );
    }
}
