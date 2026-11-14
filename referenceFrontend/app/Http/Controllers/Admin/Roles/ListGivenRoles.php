<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\IntegrationKeyList;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\ApiClient\WebhookSubscriptionList;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Roles\ShellAccess;
use App\Support\Admin\Roles\UnreadableAnswer;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles/holdings`: the report of every admin with their roles, when each holding ends and
 * when it was last used, so powers nobody uses can be taken back (docs/design.md PRM-8), a page at a time.
 * An answer the page cannot read is shown as the refusal `unexpected`, never as an error page.
 *
 * Under the holdings, for a person the API says may read the settings, who has a shell on the server
 * (R132): every holder of the global admin permission now, ticked where the setting
 * `shellAccessPersonIds` names them, with those it names who hold it no longer shown apart, and the
 * ticks saved whole by a holder of `system.setting.manage`. A refusal of either read is shown in that
 * card alone.
 *
 * Beside them, the other powers that reach past a role (PRM-8, PRM-12): for a person the API says may
 * read the keys, the keys not revoked that read personal data and those that have outlived their maker
 * (`listIntegrationKeys` with `readsPersonalData` and with `outlivesMaker`); and for one who may read the
 * outgoing webhooks, the subscriptions that carry personal data (`listWebhookSubscriptions` with
 * `carriesPersonalData`). Each list is the API's answer as it gives it, a page at a time under a cursor
 * of its own, and a refusal of one is shown in its card alone.
 */
final readonly class ListGivenRoles
{
    /** The most system admins the shell card lists: the largest page a list gives (SEC-48). */
    private const int MOST_ADMINS = 200;

    /** The query field of the cursor of the keys that read personal data. */
    public const string READING_KEYS_CURSOR = 'readingKeysCursor';

    /** The query field of the cursor of the keys that have outlived their maker. */
    public const string OUTLIVING_KEYS_CURSOR = 'outlivingKeysCursor';

    /** The query field of the cursor of the subscriptions that carry personal data. */
    public const string CARRYING_SUBSCRIPTIONS_CURSOR = 'carryingSubscriptionsCursor';

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  CurrentPerson  $person  What the signed-in person may do, which offers the shell card.
     * @param  RefusalsForPeople  $refusals  A refusal in one card, as the card shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private CurrentPerson $person,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        try {
            $holdings = $this->api->listGivenRoles(null, FormInput::query($request, 'cursor'));
        } catch (UnexpectedAnswer $failure) {
            $holdings = UnreadableAnswer::of($failure);
        }
        if ($holdings instanceof Refusal) {
            return $this->answers->refusedPage($holdings, 'listGivenRoles', 'Who holds which role');
        }

        $shell = $this->person->holds(PermissionKey::SystemSettingView) ? $this->shellAccess() : null;
        $mayReadKeys = $this->person->holds(PermissionKey::SystemIntegrationKeyView);

        return new Response($this->views->make('admin.roles.holdings', [
            'holdings' => $holdings,
            'shell' => $shell,
            'readingKeys' => $mayReadKeys ? $this->keys(true, null, FormInput::query($request, self::READING_KEYS_CURSOR)) : null,
            'outlivingKeys' => $mayReadKeys ? $this->keys(null, true, FormInput::query($request, self::OUTLIVING_KEYS_CURSOR)) : null,
            'carryingSubscriptions' => $this->person->holds(PermissionKey::SystemWebhookSubscriptionView)
                ? $this->subscriptions(FormInput::query($request, self::CARRYING_SUBSCRIPTIONS_CURSOR)) : null,
            'mayChangeShell' => $this->person->holds(PermissionKey::SystemSettingManage),
        ])->render());
    }

    /**
     * Who has a shell, or the refusal of either read it is made from.
     */
    private function shellAccess(): ShellAccess|ShownRefusal
    {
        try {
            $listed = $this->api->readSetting(ShellAccess::SETTING);
        } catch (UnexpectedAnswer $failure) {
            $listed = UnreadableAnswer::of($failure);
        }
        if ($listed instanceof Refusal) {
            return $this->refusals->forPerson($listed, 'readSetting');
        }
        try {
            $holders = $this->api->listPermissionHolders(PermissionKey::SystemGlobalAdmin->value, null, self::MOST_ADMINS);
        } catch (UnexpectedAnswer $failure) {
            $holders = UnreadableAnswer::of($failure);
        }
        if ($holders instanceof Refusal) {
            return $this->refusals->forPerson($holders, 'listPermissionHolders');
        }

        return ShellAccess::of($holders->items, $listed->value);
    }

    /**
     * One page of the keys not revoked that read personal data, or of those that have outlived their
     * maker, or the refusal of the read.
     *
     * @param  ?bool  $readsPersonalData  True for the keys that read personal data; null for either.
     * @param  ?bool  $outlivesMaker  True for the keys that have outlived their maker; null for either.
     * @param  ?string  $cursor  The list's own cursor, from the page's query.
     */
    private function keys(?bool $readsPersonalData, ?bool $outlivesMaker, ?string $cursor): IntegrationKeyList|ShownRefusal
    {
        try {
            $keys = $this->api->listIntegrationKeys(revoked: false, readsPersonalData: $readsPersonalData, outlivesMaker: $outlivesMaker, cursor: $cursor);
        } catch (UnexpectedAnswer $failure) {
            $keys = UnreadableAnswer::of($failure);
        }

        return $keys instanceof Refusal ? $this->refusals->forPerson($keys, 'listIntegrationKeys') : $keys;
    }

    /**
     * One page of the subscriptions that carry personal data, or the refusal of the read.
     *
     * @param  ?string  $cursor  The list's own cursor, from the page's query.
     */
    private function subscriptions(?string $cursor): WebhookSubscriptionList|ShownRefusal
    {
        try {
            $subscriptions = $this->api->listWebhookSubscriptions(carriesPersonalData: true, cursor: $cursor);
        } catch (UnexpectedAnswer $failure) {
            $subscriptions = UnreadableAnswer::of($failure);
        }

        return $subscriptions instanceof Refusal ? $this->refusals->forPerson($subscriptions, 'listWebhookSubscriptions') : $subscriptions;
    }
}
