<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Keys;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeIntegrationKeyRequest;
use App\ApiClient\IntegrationKey;
use App\ApiClient\Refusal;
use App\ApiClient\SetIntegrationKeyAllowedNetworksRequest;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\KeyNetworks;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/keys/{integrationKeyId}`: the Save of a key's page, which is its form ({@see ShowIntegrationKey};
 * docs/design.md INT-14, API-22, SEC-60), sending each group only where what was typed differs from what the
 * form was drawn with (the hidden fields {@see DRAWN_NAME}, {@see DRAWN_EVERY}, {@see DRAWN_BUILDING} and
 * {@see DRAWN_RANGES}, always the key's as it stood); a form sent with nothing changed calls nothing. Its calls
 * go in this one order, each with the version tag the call before it answered ({@see SeveralCallSave}):
 *
 * 1. The networks it may be used from (`setIntegrationKeyAllowedNetworks`, or
 *    `clearIntegrationKeyAllowedNetworks` where both are left blank on a key that had some). It asks a recent
 *    reauthentication, so it goes first, and nothing is saved before the dialog that confirms it is you,
 *    drawn over the page, whose one answer sends the form again whole.
 * 2. Its name and how often it is expected to call, or that it is not (`changeIntegrationKey`), both sent
 *    as typed where either changed.
 *
 * A key's permissions, its end and the app it signs people in to are fixed when it is made and are not
 * here: a key with others is a new key. A key tied to a piece of hardware is changed as any key. Each group
 * is read only where the form drew it open and the person may make its call: a group drawn disabled posts
 * nothing, and a change of one posted anyway by a person known not to be allowed it is answered as its
 * disabled control would be, before anything is sent ({@see FormOutcome::notPermitted()}).
 *
 * A refusal with nothing saved yet comes back to the page in the server's words, with what was typed, or,
 * for a reauthentication, as its dialog; one after the networks saved comes back with the refusal at its
 * field and the line that the other changes were saved ({@see SeveralCallSave::refusedAfterSaving()}). Each
 * answer leads back to the key's page, keeping where it was opened from, as the query carries it or, after
 * the dialog, as the form carries it ({@see OpenedFrom::keptOrSent()}), and acts in place, redrawing its head
 * and its form ({@see ShowIntegrationKey::DETAILS}).
 */
final readonly class ChangeIntegrationKey
{
    /** The form's name on its page. */
    public const string FORM = 'changeKey';

    /** The hidden field of the name the form was drawn with. */
    public const string DRAWN_NAME = 'drawnName';

    /** The hidden field of how often the key was expected to call as the form was drawn, in seconds, or empty for no expectation. */
    public const string DRAWN_EVERY = 'drawnHeartbeatIntervalSeconds';

    /** The hidden field that says whether the key named the building network as the form was drawn. */
    public const string DRAWN_BUILDING = 'drawnBuildingNetwork';

    /** The hidden field that holds the key's own ranges as the form was drawn, one on each line. */
    public const string DRAWN_RANGES = 'drawnRanges';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the page, or on to the dialog that confirms it is you.
     * @param  UrlGenerator  $urls  The key's page.
     * @param  RefusalsForPeople  $refusals  A refusal of a later call as a person reads it.
     * @param  CurrentPerson  $access  Whether the person may make each call.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private RefusalsForPeople $refusals,
        private CurrentPerson $access,
    ) {}

    /**
     * Change the key.
     *
     * @param  Request  $request  The form.
     * @param  string  $integrationKeyId  The key's id.
     */
    public function __invoke(Request $request, string $integrationKeyId): RedirectResponse
    {
        $page = $this->urls->route('admin.keys.show', ['integrationKeyId' => $integrationKeyId, ...OpenedFrom::keptOrSent($request)]);
        $every = FormInput::wholeNumber($request, 'heartbeatIntervalSeconds', 'Enter a whole number of seconds.');
        if ($every instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $every, self::FORM, $page);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeIntegrationKey', self::FORM, $page);
        }
        $networks = self::networksToSet($request);
        $change = self::changeToSend($request, $every);
        // A group drawn disabled posts nothing; a change of one sent anyway is answered as its disabled control would be.
        if (($networks !== null && $this->access->knownNotPermitted('setIntegrationKeyAllowedNetworks')) || ($change !== null && $this->access->knownNotPermitted('changeIntegrationKey'))) {
            return $this->outcome->notPermitted($request, self::FORM, $page);
        }
        $networks = $this->access->mayCall('setIntegrationKeyAllowedNetworks') ? $networks : null;
        $change = $this->access->mayCall('changeIntegrationKey') ? $change : null;
        $save = new SeveralCallSave($etag, count(array_filter([$networks, $change], static fn (mixed $call): bool => $call !== null)));
        $for = ['integrationKeyId' => $integrationKeyId];
        if ($networks !== null) {
            $cleared = $networks->any();
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($cleared
                ? $this->api->clearIntegrationKeyAllowedNetworks($integrationKeyId, $tag)
                : $this->api->setIntegrationKeyAllowedNetworks($integrationKeyId, new SetIntegrationKeyAllowedNetworksRequest($networks->buildingNetwork, $networks->ranges), $tag)));
            if ($refused !== null) {
                return $this->refused($request, $save, $refused, $cleared ? 'clearIntegrationKeyAllowedNetworks' : 'setIntegrationKeyAllowedNetworks', $page, $for);
            }
        }
        if ($change !== null) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->changeIntegrationKey($integrationKeyId, $change, $tag)));
            if ($refused !== null) {
                return $this->refused($request, $save, $refused, 'changeIntegrationKey', $page, $for);
            }
        }

        return $this->outcome->done($request, $page, $save->saved() ? 'The key was changed.' : 'Nothing was changed.');
    }

    /**
     * The networks to send: null where the field was not sent, the form drawing it disabled, and where they
     * are the ones the key had as the form was drawn.
     *
     * @param  Request  $request  The form.
     */
    private static function networksToSet(Request $request): ?KeyNetworks
    {
        // A field drawn disabled posts nothing: a missing box of ranges is never read as any network.
        if (! $request->has(KeyNetworks::RANGES_FIELD)) {
            return null;
        }
        $networks = KeyNetworks::sent($request);
        $drawn = new KeyNetworks(FormInput::ticked($request, self::DRAWN_BUILDING), array_map(trim(...), FormInput::lines($request, self::DRAWN_RANGES)));

        return $networks->same($drawn) ? null : $networks;
    }

    /**
     * The key's name and how often it is expected to call, as typed, the body the key's change takes: null
     * where the name was not sent, the form drawing it disabled, and where neither differs from what the form
     * was drawn with.
     *
     * @param  Request  $request  The form.
     * @param  ?int  $every  How often it is expected to call, in seconds, as typed; null for no expectation.
     */
    private static function changeToSend(Request $request, ?int $every): ?ChangeIntegrationKeyRequest
    {
        if (! $request->has('name')) {
            return null;
        }
        $name = FormInput::text($request, 'name');
        $drawnEvery = FormInput::text($request, self::DRAWN_EVERY);
        if (trim($name) === FormInput::text($request, self::DRAWN_NAME) && $every === ($drawnEvery === '' ? null : (int) $drawnEvery)) {
            return null;
        }

        return new ChangeIntegrationKeyRequest($name, $every);
    }

    /**
     * Where a call is refused: back to the page, with the line that the other changes were saved where an
     * earlier call saved ({@see SeveralCallSave::refusedAfterSaving()}), and otherwise as any refusal, with
     * what was typed, or the dialog that confirms it is you where the call asks one.
     *
     * @param  Request  $request  The form's request.
     * @param  SeveralCallSave  $save  The calls made so far.
     * @param  Refusal  $refused  The refusal.
     * @param  string  $operation  The operation refused.
     * @param  string  $page  The key's page.
     * @param  array<string, string>  $reauthenticationFor  The key, for the dialog that confirms it is you.
     */
    private function refused(Request $request, SeveralCallSave $save, Refusal $refused, string $operation, string $page, array $reauthenticationFor): RedirectResponse
    {
        return $save->refusedAfterSaving($request, $this->outcome, $this->refusals->forPerson($refused, $operation), self::FORM, $page)
            ?? $this->outcome->refused($request, $refused, $operation, self::FORM, $page, $reauthenticationFor);
    }

    /**
     * The version tag an answer carries, or its refusal.
     *
     * @param  IntegrationKey|Refusal  $answer  The API's answer.
     */
    private static function tagOf(IntegrationKey|Refusal $answer): Refusal|string
    {
        return $answer instanceof Refusal ? $answer : $answer->etag;
    }
}
