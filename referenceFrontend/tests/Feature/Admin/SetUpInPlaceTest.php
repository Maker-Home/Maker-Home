<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Clients\ShowClient;
use App\Http\Controllers\Admin\Keys\ShowIntegrationKey;
use App\Http\Middleware\AnswerModal;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The admin's set-up pages act in place (public/assets/parts.js): each press, each Save and each modal's save
 * answers 204 with MH-Go at the page it was made on, and the page read again draws each part it names
 * with the new state and the done line marked as the notice. A press whose answer shows a secret once
 * (a new key, a replaced key, a new app) is a page of its own and names no part.
 */
final class SetUpInPlaceTest extends AdminScreenTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
    }

    public function test_a_keys_save_acts_in_place_and_redraws_its_head_and_its_form(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $keyPage = 'http://localhost/admin/keys/'.A::id('door');
        $this->api->answer('PATCH', '/api/v1/integrationKeys/'.A::id('door'), 200, A::integrationKey('door', 'Front door'));

        $this->call('PATCH', '/admin/keys/'.A::id('door'), ['name' => 'Front door', 'heartbeatIntervalSeconds' => '600', 'etag' => self::SAMPLE_TAG, 'drawnName' => 'Door reader'], [], [], InPlace::pressed(ShowIntegrationKey::DETAILS, $keyPage))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $keyPage);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, ['heartbeatIntervalSeconds' => 600] + A::integrationKey('door', 'Front door'));
        $html = (string) $this->get($keyPage, InPlace::read(ShowIntegrationKey::DETAILS))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowIntegrationKey::DETAILS);
        $this->assertStringContainsString('>Front door</h1>', $parts['keyHead']);
        $this->assertStringContainsString('value="600"', $parts['keyDetails']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The key was changed.</div>', $html);
    }

    public function test_revoke_redraws_the_head_with_nothing_left_to_press_and_the_key_revoked(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $keyPage = 'http://localhost/admin/keys/'.A::id('door');
        $this->api->answer('DELETE', '/api/v1/integrationKeys/'.A::id('door'), 200, A::integrationKey('door', 'Door reader', revokedAt: A::MOMENT));

        $this->call('DELETE', '/admin/keys/'.A::id('door'), ['etag' => self::SAMPLE_TAG], [], [], InPlace::pressed(ShowIntegrationKey::DETAILS, $keyPage))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $keyPage);
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/integrationKeys/'.A::id('door')));
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, A::integrationKey('door', 'Door reader', revokedAt: A::MOMENT));
        $html = (string) $this->get($keyPage, InPlace::read(ShowIntegrationKey::DETAILS))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowIntegrationKey::DETAILS);
        $this->assertStringNotContainsString('revokeKey', $parts['keyHead']);
        $this->assertStringNotContainsString('data-testid="save"', $parts['keyHead']);
        $this->assertStringContainsString('Revoked', $parts['keyHead']);
        $this->assertMatchesRegularExpression('#<fieldset\s+disabled(="")? data-testid="keyFields">#', $parts['keyDetails']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The key was revoked. It no longer works.</div>', $html);
    }

    public function test_a_key_draws_its_presses_disabled_inside_its_head_for_a_person_who_may_only_view_it(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, A::integrationKey('door', 'Door reader'));

        $head = InPlace::part((string) $this->get('/admin/keys/'.A::id('door'))->assertOk()->getContent(), 'keyHead');

        foreach (['save', 'replaceKey', 'revokeKey'] as $control) {
            $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")?[^>]* title="'.preg_quote(NoPermission::WORDS, '/').'"[^>]* data-testid="'.$control.'"/', $head);
        }
    }

    public function test_the_presses_whose_answer_shows_a_secret_once_are_pages_and_name_no_part(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace', 'system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $this->api->answer('GET', '/api/v1/integrationKeys', 200, A::list([A::integrationKey('door', 'Door reader')]));
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, A::integrationKey('door', 'Door reader'));
        $this->api->answer('GET', '/api/v1/clients', 200, A::list([A::client('app', 'Sample app')]));

        $keys = (string) $this->get('/admin/keys')->assertOk()->getContent();
        $key = (string) $this->get('/admin/keys/'.A::id('door'))->assertOk()->getContent();
        $clients = (string) $this->get('/admin/clients')->assertOk()->getContent();

        $this->assertStringContainsString('href="http://localhost/admin/keys/new" data-testid="newKey">', $keys);
        $this->assertMatchesRegularExpression('#<form class="mh-modal__form" method="post" action="http://localhost/admin/keys/'.A::id('door').'/replacements" data-mh-page ?>#', $key);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/permissions', 200, A::list([]));
        $new = (string) $this->get('/admin/keys/new')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<form id="keyNewForm" class="mh-record__form" method="post" action="http://localhost/admin/keys/new" data-mh-page data-mh-shown-once data-testid="keyForm">#', $new, 'New key is sent by the browser itself, to its own address.');
        $this->assertStringContainsString('href="http://localhost/admin/clients/new" data-mh-modal data-mh-page data-testid="newClient">', $clients);
        foreach ([$keys, $clients] as $html) {
            $this->assertDoesNotMatchRegularExpression('#/new" data-mh-modal[^>]*data-mh-target#', $html);
        }
    }

    public function test_an_apps_save_acts_in_place_and_redraws_its_head_and_its_form(): void
    {
        $this->signInHolding(['system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit']);
        $appPage = 'http://localhost/admin/clients/'.A::id('app');
        $this->api->answer('PATCH', '/api/v1/clients/'.A::id('app'), 200, A::client('app', 'Renamed app', ['https://app.example.org/back']));

        $this->call('PATCH', '/admin/clients/'.A::id('app'), ['name' => 'Renamed app', 'returnAddresses' => 'https://app.example.org/back', 'etag' => self::SAMPLE_TAG], [], [], InPlace::pressed(ShowClient::DETAILS, $appPage))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $appPage);
        $this->api->answer('GET', '/api/v1/clients/'.A::id('app'), 200, A::client('app', 'Renamed app', ['https://app.example.org/back']));
        $html = (string) $this->get($appPage, InPlace::read(ShowClient::DETAILS))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowClient::DETAILS);
        $this->assertStringContainsString('>Renamed app</h1>', $parts['clientHead']);
        $this->assertStringContainsString('https://app.example.org/back</textarea>', $parts['clientDetails']);
        $this->assertMatchesRegularExpression('#action="'.preg_quote($appPage, '#').'" data-mh-page(="")?>#', $parts['clientHead']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The app was saved.</div>', $html);
    }
}
