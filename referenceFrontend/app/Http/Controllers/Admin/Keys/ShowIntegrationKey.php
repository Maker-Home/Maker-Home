<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Keys;

use App\ApiClient\ApiPool;
use App\ApiClient\IntegrationKey;
use App\ApiClient\IntegrationKeyState;
use App\ApiClient\Refusal;
use App\Enums\Tone;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\PermissionCatalogue;
use App\Services\Admin\RegisteredClients;
use App\Support\Admin\KeyNetworks;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\FrontendWiring;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/keys/{integrationKeyId}`: one integration key's page, which is its form (docs/design.md API-22,
 * INT-14, SEC-60, ADM-1, readIntegrationKey), under its head. Opened from the list of keys, whose address its
 * link carries ({@see IntegrationKeyList}), it steps through that list as it was filtered
 * (readIntegrationKeyNeighbors); opened from another page of the admin screens, Back alone leads there
 * ({@see OpenedFrom}); opened any other way, Back alone leads to API keys.
 *
 * Its first section, API key, holds its own fields, open and filled in, which the head's Save sends
 * ({@see ChangeIntegrationKey}): its name, how long it may go unused before a warning, and the networks it may
 * be used from. A key that no longer works, revoked or past its end, draws them disabled and has no Save, since
 * the API changes no such key, and says so once over them, with no words of permission; a person who may not change keys sees them and Save disabled with the kit's
 * words. What else the key is stands there as text: whether it signs people in and for which client, named
 * where the caller may list the clients, who made it, whose powers a key given chosen permissions shares (R71),
 * as the key's answer names them and otherwise as someone the caller may not see, when it was made and last
 * used, its end, fixed when it is made (R131), and its id. Its value is never here: it was shown once, when it
 * was made.
 *
 * Its second section, Permissions, draws what it was given in the permissions component, read only: filled
 * where given, amber where given and not usable now; where the catalogue cannot be read, how many. A key's
 * permissions are fixed when it is made, so they are no field. Its third, Unusual activity, lists its recent
 * unusual uses as the answer gives them (SEC-28), to be judged before it is revoked.
 *
 * More holds Replace the key while it works, a page of its own since its answer shows the new value once, and
 * Revoke the key while it is not revoked, which acts in place and redraws the head and the form
 * ({@see self::DETAILS}). Where the key is this site's own, the one it sends on every call (API-17), told by the
 * short public id that the key's text carries, the page and both boxes say that replacing or revoking it stops
 * every page of this site; for this site's own key that carries the mark of a first-party frontend, the box
 * that revokes it names the command that makes its replacement for the same client.
 */
final readonly class ShowIntegrationKey
{
    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'keyForm';

    /** The head of the page, a part of it. */
    public const string HEAD = 'keyHead';

    /** The part that holds the form. */
    public const string FORM_PART = 'keyDetails';

    /**
     * The parts Save, Discard and Revoke redraw (public/assets/parts.js): the head, with its status and its
     * acts, and the part that holds the form, drawn again from the key as it stands with its new version tag;
     * where it holds changes not saved, the page asks first.
     */
    public const string DETAILS = self::HEAD.' '.self::FORM_PART;

    /** What Back says where the page was not opened from the list. */
    public const string BACK_TO = 'API keys';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  AdminFeedback  $feedback  Whether a later call of the last save was refused after an earlier one saved.
     * @param  CurrentPerson  $access  Whether the person may change keys.
     * @param  FrontendWiring  $wiring  This site's own key, by its public id.
     * @param  RegisteredClients  $clients  The name of the client a key serves.
     * @param  PermissionCatalogue  $catalogue  The grid its permissions are drawn in.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list of keys, which Back leads to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminResponses $responses,
        private AdminFeedback $feedback,
        private CurrentPerson $access,
        private FrontendWiring $wiring,
        private RegisteredClients $clients,
        private PermissionCatalogue $catalogue,
        private Stepping $stepping,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with where the page was opened from and what the last sending of the form left.
     * @param  string  $integrationKeyId  The key's id.
     */
    public function __invoke(Request $request, string $integrationKeyId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $key = $this->pool->readIntegrationKey($integrationKeyId)->answer();
        if ($key instanceof Refusal) {
            return $this->responses->refusedPage($key, 'readIntegrationKey', 'API key');
        }

        $grid = $this->catalogue->grid();
        $working = $key->state === IntegrationKeyState::Working;
        $mayChange = $this->access->mayCall('changeIntegrationKey');

        return new Response($this->views->make('admin.keys.show', [
            'key' => $key,
            'maker' => $key->madeBy,
            'ownKey' => $key->publicId === $this->wiring->frontendKeyId(),
            'grid' => $grid instanceof Refusal ? null : $grid,
            'unusable' => array_values(array_diff($key->permissions, $key->grantedPermissions)),
            'clientName' => $key->clientId === null ? null : ($this->clients->namesOf([$key->clientId])[$key->clientId] ?? null),
            'working' => $working,
            'fieldsOpen' => $working && $mayChange,
            'saveWhyOff' => $working && ! $mayChange ? NoPermission::WORDS : null,
            'stateWhyOff' => self::stateWhyOff($key->state),
            'tone' => self::tone($key),
            'drawn' => KeyNetworks::of($key->allowedNetworks),
            'etag' => RecordTags::forForm($request, ChangeIntegrationKey::FORM, $key->etag),
            'othersSaved' => SeveralCallSave::othersSaved($this->feedback),
            // The neighbors are read once the key is given, and only where the list of keys opened it.
            'steps' => $this->stepping->steps($request, IntegrationKeyList::ROUTE, IntegrationKeyList::OPERATION, $integrationKeyId, 'admin.keys.show', 'integrationKeyId')
                ?? OpenedFrom::backAlone($request, $this->urls->route(IntegrationKeyList::ROUTE), self::BACK_TO),
            'kept' => OpenedFrom::kept($request),
        ])->render());
    }

    /**
     * Why a key that no longer works can't be changed, said once over its fields, which are drawn disabled
     * with no words of permission; null for a key that works, and for a state this site does not know.
     *
     * @param  IntegrationKeyState|string  $state  How the key stands, or a state a newer server added.
     */
    private static function stateWhyOff(IntegrationKeyState|string $state): ?string
    {
        return match ($state) {
            IntegrationKeyState::Revoked => 'This key is revoked and can\'t be changed or replaced.',
            IntegrationKeyState::Ended => 'This key has expired and can\'t be changed or replaced. Create a new key instead.',
            default => null,
        };
    }

    /**
     * The tone of the mark of how the key stands, in the head, as its status draws it (<x-feature::keys.key-state>).
     *
     * @param  IntegrationKey  $key  The key.
     */
    private static function tone(IntegrationKey $key): Tone
    {
        return match (true) {
            $key->state === IntegrationKeyState::Revoked, $key->state === IntegrationKeyState::Working && $key->grantedPermissions === [] => Tone::Danger,
            $key->state === IntegrationKeyState::Working && (array_diff($key->permissions, $key->grantedPermissions) !== [] || $key->quiet) => Tone::Warning,
            $key->state === IntegrationKeyState::Working => Tone::Success,
            default => Tone::Neutral,
        };
    }
}
