<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Keys;

use App\ApiClient\ApiClient;
use App\ApiClient\IntegrationKey;
use App\ApiClient\PermissionKey;
use App\ApiClient\PersonalToken;
use App\ApiClient\PersonalTokenList;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\RegisteredClients;
use App\Services\Api\RefusalsForPeople;
use App\Services\SignIn\TokenChoices;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use App\Support\SignIn\TokenChoiceWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/keys`: the integration keys, a page at a time, with when each last called and whether one
 * expected to call has gone quiet (docs/design.md API-22, INT-14), filtered as `listIntegrationKeys`
 * filters: quiet or not, revoked or not, reading personal data or not, outlived its maker or not; each
 * key with how it stands (`state`). A key that passes on sign-ins (`firstParty`, API-13) says so, with
 * the client it serves, named where the caller may list the clients; the clients are read only where a
 * key on the page serves one.
 *
 * Under the keys, the personal tokens of people (`listAllPersonalTokens`, docs/design.md API-18), a page
 * at a time by a cursor of their own, each with whose it is and what it may do in the words of the
 * server's list of the choices, read only where a token on the page is limited, and Revoke. They are read
 * only for a caller who holds `members.signIn.revoke`; for anyone else the section is drawn saying they
 * lack the permission, and nothing of the tokens is read. A refusal of the read is drawn in the section.
 */
final readonly class ListIntegrationKeys
{
    /** The query's name of the personal tokens' cursor. */
    public const string TOKENS_CURSOR = 'tokensCursor';

    /** The parts the personal tokens' presses and pages draw again. */
    public const string TOKENS_PARTS = 'personalTokensList';

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  RegisteredClients  $clients  The names of the clients the keys serve.
     * @param  CurrentPerson  $access  Whether the person may make a key, and whether people's tokens are read.
     * @param  Factory  $views  Blade.
     * @param  TokenChoices  $choices  What each personal token can do, in words.
     * @param  RefusalsForPeople  $refusals  Makes a refusal of the tokens' read fit to show.
     */
    public function __construct(
        private ApiClient $api,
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
    public function __invoke(Request $request): Response
    {
        $quiet = FormInput::yesOrNo($request, 'quiet');
        $revoked = FormInput::yesOrNo($request, 'revoked');
        $readsPersonalData = FormInput::yesOrNo($request, 'readsPersonalData');
        $outlivesMaker = FormInput::yesOrNo($request, 'outlivesMaker');
        $keys = $this->api->listIntegrationKeys($quiet, $revoked, $readsPersonalData, $outlivesMaker, FormInput::query($request, 'cursor'));
        if ($keys instanceof Refusal) {
            return $this->answers->refusedPage($keys, 'listIntegrationKeys', 'API keys');
        }

        return new Response($this->views->make('admin.keys.index', [
            'keys' => $keys,
            'clientNames' => $this->clients->namesOf(array_map(static fn (IntegrationKey $key): ?string => $key->clientId, $keys->items)),
            'quiet' => $quiet,
            'revoked' => $revoked,
            'readsPersonalData' => $readsPersonalData,
            'outlivesMaker' => $outlivesMaker,
            'mayManage' => $this->access->holds(PermissionKey::SystemIntegrationKeyManage),
            ...$this->tokens($this->access->holds(PermissionKey::MembersSignInRevoke), FormInput::query($request, self::TOKENS_CURSOR)),
        ])->render());
    }

    /**
     * The page of personal tokens the section draws, and the words of what each may do.
     *
     * @param  bool  $mayRevoke  Whether the caller holds the permission; nothing is read where not.
     * @param  ?string  $cursor  The cursor of the page asked for; null for the first.
     * @return array{tokens: PersonalTokenList|ShownRefusal|null, tokenWords: TokenChoiceWords} The tokens null where nothing was read.
     */
    private function tokens(bool $mayRevoke, ?string $cursor): array
    {
        if (! $mayRevoke) {
            return ['tokens' => null, 'tokenWords' => new TokenChoiceWords([])];
        }
        $tokens = $this->api->listAllPersonalTokens(null, $cursor);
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
