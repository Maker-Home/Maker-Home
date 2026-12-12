<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\AddedWebhookSubscription;
use App\ApiClient\AddWebhookSubscriptionRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\HookName;
use App\ApiClient\Refusal;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\ReauthenticationFor;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/webhooks/new`: sends the new subscription's form ({@see ShowNewWebhookSubscription};
 * docs/design.md INT-8, SEC-59), by `addWebhookSubscription`, which asks for a reauthentication each time. The
 * form posts to its own address, so the dialog that confirms it is you sends it again there, and a refusal
 * comes back to the form with what was typed. Its answer carries the signing secret, shown on the page this
 * once and never kept: the page is drawn in answer to the form, and is not stored along the way. The call
 * takes no idempotency key, since a kept answer would keep the secret, so the page says that reloading it adds
 * another webhook. "I have copied it" leads to the new subscription's page, stepping through the list.
 */
final readonly class AddWebhookSubscription
{
    /** What the page that shows the secret says of a reload: the browser sends the form again, and nothing replays the first answer. */
    public const string AGAIN = 'Don\'t reload this page: that can add another webhook.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenResponses  $answers  Settles a refusal or a reauthentication.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenResponses $answers,
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send the form.
     *
     * @param  Request  $request  The form, with `address` and `hooks[]`.
     */
    public function __invoke(Request $request): View|RedirectResponse
    {
        $address = FormInput::sent($request, 'address') ?? '';
        $hookNames = FormInput::values($request, 'hooks');

        return self::answer(
            $this->api->addWebhookSubscription(self::body($address, $hookNames)),
            $this->answers,
            $this->views,
            $this->urls,
            new ReauthenticationFor([], $request),
            ['address' => $address, 'hooks' => $hookNames],
        );
    }

    /**
     * The operation's body. A name that is not a hook of the catalogue is left out, as the form can only
     * offer the catalogue's.
     *
     * @param  string  $address  The address.
     * @param  list<string>  $hookNames  The hooks chosen.
     */
    public static function body(string $address, array $hookNames): AddWebhookSubscriptionRequest
    {
        $hooks = array_values(array_filter(array_map(HookName::tryFrom(...), $hookNames)));

        return new AddWebhookSubscriptionRequest($address, $hooks);
    }

    /**
     * The page for the operation's answer: the secret shown once, or the browser sent back with the
     * refusal, or sent to give the reauthentication.
     *
     * @param  AddedWebhookSubscription|Refusal  $answer  The answer.
     * @param  IntegrationScreenResponses  $answers  Settles a refusal.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  ?ReauthenticationFor  $reauthentication  The record and the form, for a reauthentication the API asks for.
     * @param  array<string, string|list<string>>  $typed  What was typed and ticked, to fill the form again.
     */
    public static function answer(AddedWebhookSubscription|Refusal $answer, IntegrationScreenResponses $answers, Factory $views, UrlGenerator $urls, ?ReauthenticationFor $reauthentication, array $typed): View|RedirectResponse
    {
        if ($answer instanceof AddedWebhookSubscription) {
            return $views->make('admin.hooks.secret', [
                'subscription' => $answer->webhookSubscription,
                'signingSecret' => $answer->signingSecret,
                'heading' => 'The webhook was added',
                'again' => self::AGAIN,
                'copied' => $urls->route('admin.webhooks.show', [
                    'webhookSubscriptionId' => $answer->webhookSubscription->id,
                    ListAddress::FIELD => $urls->route(WebhookSubscriptionList::ROUTE, [], false),
                ]),
            ]);
        }

        return $answers->refused($answer, 'addWebhookSubscription', $urls->route('admin.webhooks.new'), $reauthentication, $typed, null);
    }
}
