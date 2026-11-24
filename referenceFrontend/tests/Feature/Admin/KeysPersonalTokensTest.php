<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Keys\ListIntegrationKeys;
use App\Http\Middleware\AnswerModal;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The Personal tokens section of the page of keys (docs/design.md API-18): every person's personal token
 * the admin is shown, a page at a time by its own cursor, each with whose it is and what it may do, and
 * Revoke behind its box, which sends the token's person and id and draws the section again in place. For
 * an admin who may not revoke sign-ins the section says so and nothing of the tokens is read.
 */
final class KeysPersonalTokensTest extends AdminTestCase
{
    private const string PAGE = '/admin/keys';

    private const string TOKENS = '/api/v1/personalTokens';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->always('GET', '/api/v1/integrationKeys', 200, A::list([]));
    }

    public function test_the_section_lists_each_token_with_its_person_and_a_page_at_a_time(): void
    {
        $this->holding(PermissionKey::SystemIntegrationKeyView, PermissionKey::MembersPersonalTokenDelete, PermissionKey::MembersPersonalTokenView, PermissionKey::MembersSignInSessionDelete, PermissionKey::MembersSignInSessionView, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView);
        $limited = ['scopes' => ['certificationsRead', 'rolePowers']] + A::personalToken('door', 'Door script', A::personSummary('other', 'Other Member'));
        $this->api->answer('GET', self::TOKENS, 200, A::list([A::personalToken('script', 'Calendar script', A::personSummary('card', 'Card Person')), $limited], 'moreTokens'));
        $this->api->answer('GET', '/api/v1/people/'.self::ME.'/personalTokenScopes', 200, A::personalTokenScopes());

        $page = $this->get(self::PAGE.'?tokensCursor=thisPage&cursor=keysPage')->assertOk();
        $section = InPlace::part((string) $page->getContent(), ListIntegrationKeys::TOKENS_PARTS);

        $this->assertSame('thisPage', $this->api->callsTo('GET', self::TOKENS)[0]['query']['cursor']);
        $this->assertArrayNotHasKey('personId', $this->api->callsTo('GET', self::TOKENS)[0]['query']);
        $page->assertSeeInOrder(['data-testid="integrationKeys"', 'data-testid="personalTokens"'], false);
        $this->assertStringContainsString('<h2 class="card-title" id="personalTokensTitle">Personal tokens</h2>', $section);
        foreach (['Person', 'Name', 'What it may do', 'Created', 'Last used', 'Expires'] as $heading) {
            $this->assertStringContainsString('<th scope="col">'.$heading.'</th>', $section);
        }
        $this->assertStringContainsString('<a href="http://localhost/admin/people/'.A::id('card').'">Card Person</a>', $section);
        foreach (['Calendar script', 'Everything they can do', 'Not used yet', 'Door script', 'Certifications: read, with their admin work.'] as $words) {
            $this->assertStringContainsString($words, $section);
        }
        $this->assertStringContainsString('href="http://localhost/admin/keys?cursor=keysPage&amp;tokensCursor=moreTokens" rel="next" data-testid="nextPage" data-mh-target="'.ListIntegrationKeys::TOKENS_PARTS.'"', $section, 'The next page keeps the keys\' page and draws the section again.');
    }

    public function test_revoke_asks_first_naming_the_person_and_the_token(): void
    {
        $this->holding(PermissionKey::SystemIntegrationKeyView, PermissionKey::MembersPersonalTokenDelete, PermissionKey::MembersPersonalTokenView, PermissionKey::MembersSignInSessionDelete, PermissionKey::MembersSignInSessionView);
        $this->api->answer('GET', self::TOKENS, 200, A::list([A::personalToken('script', 'Calendar script', A::personSummary('card', 'Card Person'))]));

        $section = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ListIntegrationKeys::TOKENS_PARTS);

        $this->assertStringContainsString('Revoke Card Person\'s token Calendar script?', $section);
        $this->assertStringContainsString('Scripts that use it stop working at once. Card Person is told.', $section);
        $this->assertStringContainsString('action="http://localhost/admin/keys/people/'.A::id('card').'/personalTokens/'.A::id('script').'" data-mh-target="'.ListIntegrationKeys::TOKENS_PARTS.'"', $section);
        $this->assertStringContainsString('<button type="submit" class="btn btn-danger">Revoke</button>', $section);
    }

    public function test_revoke_sends_the_persons_token_once_and_draws_the_section_again_in_place(): void
    {
        $this->holding(PermissionKey::SystemIntegrationKeyView, PermissionKey::MembersPersonalTokenDelete, PermissionKey::MembersPersonalTokenView, PermissionKey::MembersSignInSessionDelete, PermissionKey::MembersSignInSessionView);
        $this->api->answer('DELETE', '/api/v1/people/'.A::id('card').'/personalTokens/'.A::id('script'), 204);
        $this->api->answer('GET', self::TOKENS, 200, A::list([]));
        $from = 'http://localhost'.self::PAGE.'?tokensCursor=thisPage';

        $this->call('DELETE', '/admin/keys/people/'.A::id('card').'/personalTokens/'.A::id('script'), [], [], [], InPlace::pressed(ListIntegrationKeys::TOKENS_PARTS, $from))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $from);
        $html = (string) $this->get(self::PAGE.'?tokensCursor=thisPage', InPlace::read(ListIntegrationKeys::TOKENS_PARTS))->assertOk()->getContent();

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/people/'.A::id('card').'/personalTokens/'.A::id('script')));
        $this->assertStringContainsString('data-mh-notice data-testid="done">The token was revoked. It no longer works.', $html);
        $this->assertStringContainsString('No personal tokens.', InPlace::part($html, ListIntegrationKeys::TOKENS_PARTS));
    }

    public function test_revoke_sent_as_a_plain_form_goes_back_to_the_page_of_keys(): void
    {
        $this->holding(PermissionKey::SystemIntegrationKeyView, PermissionKey::MembersPersonalTokenDelete, PermissionKey::MembersPersonalTokenView, PermissionKey::MembersSignInSessionDelete, PermissionKey::MembersSignInSessionView);
        $this->api->answer('DELETE', '/api/v1/people/'.A::id('card').'/personalTokens/'.A::id('script'), 204);

        $this->delete('/admin/keys/people/'.A::id('card').'/personalTokens/'.A::id('script'))->assertStatus(303)->assertRedirect('http://localhost'.self::PAGE);

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/people/'.A::id('card').'/personalTokens/'.A::id('script')));
    }

    public function test_a_refused_revoke_says_so_in_the_servers_words_and_keeps_the_row(): void
    {
        $this->holding(PermissionKey::SystemIntegrationKeyView, PermissionKey::MembersPersonalTokenDelete, PermissionKey::MembersPersonalTokenView, PermissionKey::MembersSignInSessionDelete, PermissionKey::MembersSignInSessionView);
        $this->api->answer('DELETE', '/api/v1/people/'.A::id('card').'/personalTokens/'.A::id('script'), 429, A::refusal('overLimit', 'Too many requests. Try again in a minute.'));
        $this->api->answer('GET', self::TOKENS, 200, A::list([A::personalToken('script', 'Calendar script', A::personSummary('card', 'Card Person'))]));

        $this->call('DELETE', '/admin/keys/people/'.A::id('card').'/personalTokens/'.A::id('script'), [], [], [], InPlace::pressed(ListIntegrationKeys::TOKENS_PARTS, 'http://localhost'.self::PAGE));
        $html = (string) $this->get(self::PAGE, InPlace::read(ListIntegrationKeys::TOKENS_PARTS))->assertOk()->getContent();

        $this->assertStringContainsString('Too many requests. Try again in a minute.', $html);
        $this->assertStringContainsString('Calendar script', InPlace::part($html, ListIntegrationKeys::TOKENS_PARTS));
    }

    public function test_the_section_is_drawn_saying_so_and_reads_nothing_for_an_admin_who_may_not_revoke_sign_ins(): void
    {
        $this->holding(PermissionKey::SystemIntegrationKeyView, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView);

        $section = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ListIntegrationKeys::TOKENS_PARTS);

        $this->assertStringContainsString('Personal tokens', $section);
        $this->assertStringContainsString('Needs permission to revoke sign-ins.', $section);
        $this->assertStringNotContainsString('Revoke', str_replace('revoke sign-ins', '', $section));
        $this->assertSame([], $this->api->callsTo('GET', self::TOKENS));
    }

    public function test_an_empty_section_says_so(): void
    {
        $this->holding(PermissionKey::SystemIntegrationKeyView, PermissionKey::MembersPersonalTokenDelete, PermissionKey::MembersPersonalTokenView, PermissionKey::MembersSignInSessionDelete, PermissionKey::MembersSignInSessionView);
        $this->api->answer('GET', self::TOKENS, 200, A::list([]));

        $section = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ListIntegrationKeys::TOKENS_PARTS);

        $this->assertStringContainsString('No personal tokens.', $section);
        $this->assertStringNotContainsString('data-testid="cursorPages"', $section);
    }
}
