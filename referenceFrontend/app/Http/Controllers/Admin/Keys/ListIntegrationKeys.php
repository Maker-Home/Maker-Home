<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Keys;

use App\ApiClient\ApiPool;
use App\ApiClient\IntegrationKey;
use App\ApiClient\PendingCall;
use App\ApiClient\PersonalToken;
use App\ApiClient\PersonalTokenList;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\RegisteredClients;
use App\Services\Api\RefusalsForPeople;
use App\Services\SignIn\TokenChoices;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Api\ShownRefusal;
use App\Support\SignIn\TokenChoiceWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/keys`: the integration keys, a page at a time, with when each last called and whether one
 * expected to call has gone quiet (docs/design.md API-22, INT-14, ADM-1), drawn from what the list
 * declares ({@see IntegrationKeyList}): its address is read by the list's reader, which keeps what the
 * operation allows and drops the rest, and the API is asked with that, paged by its cursor. Over the keys
 * stands the list's bar ({@see ListBars}): Views, with the saved views of the report `integrationKeyList`;
 * then the bar's one form, with Revoked, Stopped checking in, Can see personal data and Maker can no
 * longer back it, sent by its one Apply; then Clear all.
 * An address the reader had to mend is answered with a redirect to the address as mended before anything
 * is read for the bar; the personal tokens' own cursor is no field of the list, and is left as it is. Each
 * key with how it stands (`state`), its name leading to its page with the list's address, so the page steps
 * through the list as it was filtered. A key that passes on sign-ins (`firstParty`, API-13) says so, with
 * the client it serves, named where the caller may list the clients; the clients are read only where a
 * key on the page serves one.
 *
 * Under the keys, the personal tokens of people (`listAllPersonalTokens`, docs/design.md API-18), a page
 * at a time by a cursor of their own, each with whose it is and what it may do in the words of the
 * server's list of the choices, read only where a token on the page is limited, and Revoke. They are read
 * only for a caller who may call `listAllPersonalTokens`; for anyone else the section is drawn saying they
 * lack the permission, and nothing of the tokens is read. A refusal of the read is drawn in the section.
 */
final readonly class ListIntegrationKeys
{
    /** The query's name of the personal tokens' cursor. */
    public const string TOKENS_CURSOR = 'tokensCursor';

    /** The parts the personal tokens' presses and pages draw again. */
    public const string TOKENS_PARTS = 'personalTokensList';

    /**
     * The name of the form of a personal token's Revoke, by the token, whose refusal its row draws.
     *
     * @param  string  $personalTokenId  The token's id.
     */
    public static function revokeForm(string $personalTokenId): string
    {
        return 'revokeToken-'.$personalTokenId;
    }

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  IntegrationKeyList  $list  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  RegisteredClients  $clients  The names of the clients the keys serve.
     * @param  CurrentPerson  $access  Whether the person may make a key, and whether people's tokens are read.
     * @param  Factory  $views  Blade.
     * @param  TokenChoices  $choices  What each personal token can do, in words.
     * @param  RefusalsForPeople  $refusals  Makes a refusal of the tokens' read fit to show.
     */
    public function __construct(
        private ApiPool $pool,
        private IntegrationKeyList $list,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminAnswers $answers,
        private RegisteredClients $clients,
        private CurrentPerson $access,
        private Factory $views,
        private TokenChoices $choices,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->access->token();
        $list = $this->lists->named(IntegrationKeyList::ROUTE, IntegrationKeyList::OPERATION);
        $given = array_diff_key($request->query->all(), [self::TOKENS_CURSOR => true]);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $given));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $given, $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        // What the bar reads goes in the first round; the list itself once the address stands.
        $this->bars->ask($list, $query);
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        // The keys and the people's personal tokens under them, together.
        $askedTokens = $this->access->mayCall('listAllPersonalTokens') ? $this->pool->listAllPersonalTokens(null, FormInput::query($request, self::TOKENS_CURSOR), returnTotalSize: true) : null;
        $keys = $this->list->page($query);
        if ($keys instanceof Refusal) {
            return $this->answers->refusedPage($keys, 'listIntegrationKeys', 'API keys');
        }
        $filters = $query->withoutPage();

        return new Response($this->views->make('admin.keys.index', [
            'keys' => $keys,
            'clientNames' => $this->clients->namesOf(array_map(static fn (IntegrationKey $key): ?string => $key->clientId, $keys->items)),
            'bar' => $bar,
            'filtered' => $filters !== [],
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $filters,
            'from' => $this->bars->from($list, $query),
            ...$this->tokens($askedTokens),
        ])->render());
    }

    /**
     * The page of personal tokens the section draws, and the words of what each may do.
     *
     * @param  ?PendingCall<PersonalTokenList>  $asked  The page asked; null where the caller does not hold the permission, and nothing is read.
     * @return array{tokens: PersonalTokenList|ShownRefusal|null, tokenWords: TokenChoiceWords} The tokens null where nothing was read.
     */
    private function tokens(?PendingCall $asked): array
    {
        if ($asked === null) {
            return ['tokens' => null, 'tokenWords' => new TokenChoiceWords([])];
        }
        $tokens = $asked->answer();
        if ($tokens instanceof Refusal) {
            return ['tokens' => $this->refusals->forPerson($tokens, 'listAllPersonalTokens'), 'tokenWords' => new TokenChoiceWords([])];
        }
        $readerId = $this->access->id();

        return [
            'tokens' => $tokens,
            'tokenWords' => $readerId === null ? new TokenChoiceWords([]) : $this->choices->wordsFor($readerId, array_map(static fn (PersonalToken $token): array => $token->scopes, $tokens->items)),
        ];
    }
}
