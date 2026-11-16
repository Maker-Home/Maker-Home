<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\AddedWebhookSubscription;
use App\ApiClient\AddWebhookSubscriptionRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\HookName;
use App\ApiClient\Refusal;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\ReauthenticationFor;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Sends the new subscription's form (docs/design.md INT-8, SEC-59), by `addWebhookSubscription`, which
 * asks for a reauthentication each time. Its answer carries the signing secret, shown on the page this once
 * and never kept: the page is drawn in answer to the form, and is not stored along the way.
 */
final readonly class AddWebhookSubscription
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenAnswers  $answers  Settles a refusal or a reauthentication.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenAnswers $answers,
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send the form.
     *
     * @param  Request  $request  The form, with `address`, `hooks[]` and `carriesPersonalData`.
     */
    public function __invoke(Request $request): View|RedirectResponse
    {
        $address = FormInput::sent($request, 'address') ?? '';
        $hookNames = FormInput::values($request, 'hooks');
        $carriesPersonalData = FormInput::ticked($request, 'carriesPersonalData');

        return self::answer(
            $this->api->addWebhookSubscription(self::body($address, $hookNames, $carriesPersonalData)),
            $this->answers,
            $this->views,
            $this->urls,
            new ReauthenticationFor([], $request),
            ['address' => $address, 'hooks' => $hookNames, 'carriesPersonalData' => $carriesPersonalData ? '1' : '0'],
        );
    }

    /**
     * The operation's body. A name that is not a hook of the catalogue is left out, as the form can only
     * offer the catalogue's.
     *
     * @param  string  $address  The address.
     * @param  list<string>  $hookNames  The hooks chosen.
     * @param  bool  $carriesPersonalData  Whether its deliveries carry personal data.
     */
    public static function body(string $address, array $hookNames, bool $carriesPersonalData): AddWebhookSubscriptionRequest
    {
        $hooks = array_values(array_filter(array_map(HookName::tryFrom(...), $hookNames)));

        return new AddWebhookSubscriptionRequest($address, $hooks, $carriesPersonalData);
    }

    /**
     * The page for the operation's answer: the secret shown once, or the browser sent back with the
     * refusal, or sent to give the reauthentication.
     *
     * @param  AddedWebhookSubscription|Refusal  $answer  The answer.
     * @param  IntegrationScreenAnswers  $answers  Settles a refusal.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  ?ReauthenticationFor  $reauthentication  The record and the form, for a reauthentication the API asks for.
     * @param  array<string, string|list<string>>  $typed  What was typed and ticked, to fill the form again.
     */
    public static function answer(AddedWebhookSubscription|Refusal $answer, IntegrationScreenAnswers $answers, Factory $views, UrlGenerator $urls, ?ReauthenticationFor $reauthentication, array $typed): View|RedirectResponse
    {
        if ($answer instanceof AddedWebhookSubscription) {
            return $views->make('admin.hooks.secret', [
                'subscription' => $answer->webhookSubscription,
                'signingSecret' => $answer->signingSecret,
                'heading' => 'The webhook was added',
            ]);
        }

        return $answers->settle($answer, 'addWebhookSubscription', $urls->route('admin.webhooks.new'), '', $reauthentication, $typed);
    }
}
