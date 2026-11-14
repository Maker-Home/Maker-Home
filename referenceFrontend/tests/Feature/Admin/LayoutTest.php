<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Services\SignIn\SessionSignInStore;
use App\Support\FrontendWiring;
use App\Support\SignIn\TokenGrant;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * What every signed-in layout shares: the organization's name, read from the API once a page and never
 * written into a view (docs/design.md OPS-9), and the way to the server's own security page, which comes
 * back to the page the person left (SEC-2, the contract's `x-signInPages.signInAndSecurity`).
 */
final class LayoutTest extends AdminScreenTestCase
{
    public function test_an_admin_page_names_the_organization_as_the_api_answers_it_read_once(): void
    {
        $this->signedIn();
        $this->api->answer('GET', '/api/v1/organization', 200, ['name' => 'A Workshop Of Its Own', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null]);
        $this->api->answer('GET', '/api/v1/roles', 200, A::list([]));

        $page = $this->get('/admin/roles');

        self::assertAdminPage($page);
        $page->assertSee('<title>Roles · A Workshop Of Its Own</title>', false);
        $page->assertSee('data-testid="organizationName">A Workshop Of Its Own</a>', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/organization'), 'The organization is read once for the page.');
    }

    public function test_where_the_api_does_not_answer_the_name_the_page_names_the_system(): void
    {
        $this->signedIn();
        $this->api->answer('GET', '/api/v1/organization', 503, A::refusal('unavailable', 'Later.'));
        $this->api->answer('GET', '/api/v1/roles', 200, A::list([]));

        $this->get('/admin/roles')->assertOk()->assertSee('<title>Roles · MakerHome</title>', false);
    }

    public function test_every_admin_page_leads_to_the_servers_security_page_and_back_to_the_page_left(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->answer('GET', '/api/v1/roles', 200, A::list([]));
        $this->get('/admin/roles?cursor=next')->assertSee('href="http://localhost/signInAndSecurity?returnTo=%2Fadmin%2Froles%3Fcursor%3Dnext"', false);

        $toServer = $this->get('/signInAndSecurity?returnTo=%2Fadmin%2Froles%3Fcursor%3Dnext');

        $toServer->assertStatus(303);
        $clientId = $this->app->make(FrontendWiring::class)->clientId();
        $this->assertSame('https://signin.mh.test/signIn/security?client='.rawurlencode($clientId).'&returnAddress='.rawurlencode('http://localhost/freshProof/return'), $toServer->headers->get('Location'));
        $this->get('/freshProof/return')->assertStatus(303)->assertRedirect('/admin/roles?cursor=next');
        $this->get('/freshProof/return')->assertNotFound();
    }

    public function test_the_way_back_from_the_security_page_never_leads_to_another_site(): void
    {
        $this->signInHolding([]);

        foreach (['//elsewhere.example/admin', 'https://elsewhere.example/', '/\\elsewhere.example'] as $returnTo) {
            $this->get('/signInAndSecurity?returnTo='.rawurlencode($returnTo))->assertStatus(303);
            $this->get('/freshProof/return')->assertRedirect('/');
        }
    }

    public function test_a_browser_nobody_is_signed_in_through_is_sent_to_sign_in_first(): void
    {
        $this->get('/signInAndSecurity?returnTo=%2Fadmin')->assertRedirectContains('/signIn?returnTo=');
    }

    /**
     * Sign a person in who may view roles, leaving the organization's answer to the test.
     */
    private function signedIn(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->answer('GET', '/api/v1/tokens/current', 200, A::currentToken($this->personId, $this->sessionId));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/permissions', 200, A::list([A::personPermission('system.role.view')]));
    }
}
