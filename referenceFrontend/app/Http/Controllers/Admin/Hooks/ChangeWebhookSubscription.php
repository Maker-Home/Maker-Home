<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangedWebhookSubscription;
use App\ApiClient\ChangeWebhookSubscriptionRequest;
use App\ApiClient\HookName;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\WebhookSubscription;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\AnswersWith;
use App\Support\Admin\FormInput;
use App\Support\Admin\ReauthenticationFor;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Sends a subscription's changed form (docs/design.md INT-8, R70), by `changeWebhookSubscription`, which
 * asks for a reauthentication each time. Only what the person changed is sent: the form carries the address,
 * the hooks and the personal-data tick as the page drew them (`drawn[...]`), and each is sent only where
 * what was sent differs from that, never because another admin changed the subscription since the page
 * was drawn. A field the form drew no value for is compared with the subscription as it stands. A new
 * address gets a new signing secret,
 * which the page shows this once, as when the subscription was added. Saved otherwise, back to the
 * subscription's page, which says so. Refused, the form's own page ({@see ShowWebhookSubscriptionForm})
 * comes back with the address, the hooks and the personal-data tick as they were sent.
 */
#[AnswersWith(PageReason::ShownOnce)]
final readonly class ChangeWebhookSubscription
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenAnswers  $answers  Settles a refusal or a reauthentication.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenAnswers $answers,
        private FormOutcome $outcome,
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send what changed.
     *
     * @param  Request  $request  The form, with `address`, `hooks[]`, `carriesPersonalData` and the
     *                            values drawn: `drawn[address]`, `drawn[hooks]` (the names, a space
     *                            between) and `drawn[carriesPersonalData]` (`1` or `0`).
     * @param  string  $webhookSubscriptionId  The subscription's id.
     */
    public function __invoke(Request $request, string $webhookSubscriptionId): View|Response|RedirectResponse
    {
        $current = $this->api->readWebhookSubscription($webhookSubscriptionId);
        if (! $current instanceof WebhookSubscription) {
            return $this->answers->unreadable($current, 'readWebhookSubscription', 'Outgoing webhook');
        }
        $page = $this->urls->route('admin.webhooks.show', ['webhookSubscriptionId' => $webhookSubscriptionId]);
        $form = $this->urls->route('admin.webhooks.edit', ['webhookSubscriptionId' => $webhookSubscriptionId]);
        $address = FormInput::sent($request, 'address') ?? $current->address;
        $hookNames = FormInput::values($request, 'hooks');
        $carriesPersonalData = FormInput::ticked($request, 'carriesPersonalData');
        $drawn = FormInput::named($request, 'drawn');
        $etag = RecordTags::sent($request);
        $typed = ['address' => $address, 'hooks' => $hookNames, 'carriesPersonalData' => $carriesPersonalData ? '1' : '0', RecordTags::FIELD => $etag ?? ''];
        if ($etag === null) {
            return $this->answers->untagged('changeWebhookSubscription', $form, $typed);
        }
        $body = self::changes(self::drawnOrCurrent($current, $drawn), $address, $hookNames, $carriesPersonalData);
        if ($body === null) {
            return $this->outcome->done($request, $page, 'Nothing was changed.');
        }

        return self::answer(
            $this->api->changeWebhookSubscription($webhookSubscriptionId, $body, $etag),
            $webhookSubscriptionId,
            $request,
            $this->answers,
            $this->outcome,
            $this->views,
            $this->urls,
            new ReauthenticationFor(['webhookSubscriptionId' => $webhookSubscriptionId], $request),
            $typed,
        );
    }

    /**
     * What each field is compared with: the value the page drew, or where the form drew none, the
     * subscription as it stands.
     *
     * @param  WebhookSubscription  $current  The subscription as it stands.
     * @param  array<string, string>  $drawn  The form's `drawn` values.
     * @return array{address: string, hooks: list<string>, carriesPersonalData: bool}
     */
    private static function drawnOrCurrent(WebhookSubscription $current, array $drawn): array
    {
        $drawnHooks = $drawn['hooks'] ?? null;

        return [
            'address' => $drawn['address'] ?? $current->address,
            'hooks' => $drawnHooks === null
                ? array_map(static fn (HookName|string $hook): string => $hook instanceof HookName ? $hook->value : $hook, $current->hooks)
                : array_values(array_filter(explode(' ', $drawnHooks), static fn (string $name): bool => $name !== '')),
            'carriesPersonalData' => isset($drawn['carriesPersonalData']) ? $drawn['carriesPersonalData'] === '1' : $current->carriesPersonalData,
        ];
    }

    /**
     * The operation's body: each field that differs from what it is compared with.
     *
     * @param  array{address: string, hooks: list<string>, carriesPersonalData: bool}  $before  What each field is compared with.
     * @param  string  $address  The address sent.
     * @param  list<string>  $hookNames  The hooks chosen; a name not in the catalogue is left out.
     * @param  bool  $carriesPersonalData  Whether it is to carry personal data.
     * @return ?ChangeWebhookSubscriptionRequest Null when nothing differs.
     */
    public static function changes(array $before, string $address, array $hookNames, bool $carriesPersonalData): ?ChangeWebhookSubscriptionRequest
    {
        $hooks = array_values(array_filter(array_map(HookName::tryFrom(...), $hookNames)));
        $beforeNames = $before['hooks'];
        $chosenNames = array_map(static fn (HookName $hook): string => $hook->value, $hooks);
        sort($beforeNames);
        sort($chosenNames);
        $body = new ChangeWebhookSubscriptionRequest(
            $address === $before['address'] ? Omitted::Field : $address,
            $chosenNames === $beforeNames ? Omitted::Field : $hooks,
            $carriesPersonalData === $before['carriesPersonalData'] ? Omitted::Field : $carriesPersonalData,
        );

        return $body->address === Omitted::Field && $body->hooks === Omitted::Field && $body->carriesPersonalData === Omitted::Field ? null : $body;
    }

    /**
     * The page for the operation's answer: a new secret shown once, the change said, or the browser
     * sent back with the refusal or to give the reauthentication.
     *
     * @param  ChangedWebhookSubscription|Refusal  $answer  The answer.
     * @param  string  $webhookSubscriptionId  The subscription's id.
     * @param  Request  $request  The form.
     * @param  IntegrationScreenAnswers  $answers  Settles a refusal.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  ?ReauthenticationFor  $reauthentication  The record and the form, for a reauthentication the API asks for.
     * @param  array<string, string|list<string>>  $typed  What was typed and ticked, to fill the form again after a refusal.
     */
    public static function answer(ChangedWebhookSubscription|Refusal $answer, string $webhookSubscriptionId, Request $request, IntegrationScreenAnswers $answers, FormOutcome $outcome, Factory $views, UrlGenerator $urls, ?ReauthenticationFor $reauthentication, array $typed = []): View|RedirectResponse
    {
        $page = $urls->route('admin.webhooks.show', ['webhookSubscriptionId' => $webhookSubscriptionId]);
        if ($answer instanceof Refusal) {
            return $answers->settle($answer, 'changeWebhookSubscription', $urls->route('admin.webhooks.edit', ['webhookSubscriptionId' => $webhookSubscriptionId]), '', $reauthentication, $typed);
        }
        if ($answer->signingSecret !== null) {
            return $views->make('admin.hooks.secret', [
                'subscription' => $answer->webhookSubscription,
                'signingSecret' => $answer->signingSecret,
                'heading' => 'The URL was changed. It has a new signing secret',
            ]);
        }

        return $outcome->done($request, $page, 'The webhook was saved.');
    }
}
