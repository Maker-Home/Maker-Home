<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Plugins;

use App\ApiClient\ApiClient;
use App\ApiClient\PluginSettingChoiceList;
use App\Enums\PageReason;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\RespondsWith;
use App\Support\Kit\Combobox;
use App\Support\Kit\NoPermission;
use App\Support\Search\TypedWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET|POST|PATCH /admin/plugins/{pluginId}/choices?list=`: what a setting of a plugin, or a field of one of
 * its maps of picks, may be picked as (docs/design.md INT-17), by `listPluginSettingChoices` for the plugin's
 * list the address names: up to {@see Combobox::ROWS} whose name holds the words searched for (the field
 * `search`, of the address or of the body), as the rows of the kit's combobox (<x-combobox value>) that
 * picks it on the plugin's page. With script the combobox asks it by POST as a person types and reads its
 * rows. With script off the combobox's Search sends the plugin's whole form here, by its POST marked
 * PATCH, so no field of it, a key above all, stands in an address: nothing of it is read but the words, and
 * the page shows the list's first rows with its own search. A person who may not make the call is told so
 * in the kit's sentence, and nothing is asked; a refused list is drawn in the server's words, a plugin not
 * connected among them.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class SearchPluginChoices
{
    /** The address's field of the plugin's list. */
    public const string LIST = 'list';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  Who is calling, read first, and what they may call.
     * @param  RefusalsForPeople  $refusals  A refused list as a person reads it.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The search's own address, and the plugin's page.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list in its address and the words in its address or its body.
     * @param  string  $pluginId  The installed plugin's id.
     */
    public function __invoke(Request $request, string $pluginId): Response
    {
        $this->access->token();
        $list = FormInput::query($request, self::LIST) ?? '';
        $words = $request->isMethod('GET') ? TypedWords::from($request)->text : trim(FormInput::text($request, TypedWords::FIELD));
        $allowed = $this->access->mayCall('listPluginSettingChoices');
        $found = $allowed && $list !== '' ? $this->api->listPluginSettingChoices($pluginId, $list, $words === '' ? null : $words, limit: Combobox::ROWS) : null;
        $refusal = $found === null || $found instanceof PluginSettingChoiceList ? null : $this->refusals->forPerson($found, 'listPluginSettingChoices');

        return new Response($this->views->make('admin.plugins.choices', [
            'pluginId' => $pluginId,
            'list' => $list,
            'back' => $this->urls->route('admin.plugins.show', ['pluginId' => $pluginId]),
            'words' => $words,
            'whyOff' => $allowed ? null : NoPermission::WORDS,
            'found' => $found instanceof PluginSettingChoiceList ? $found->items : [],
            'more' => $found instanceof PluginSettingChoiceList && $found->nextCursor !== null,
            'refusal' => $refusal,
        ])->render(), $refusal === null ? 200 : AdminResponses::statusOf($refusal));
    }
}
