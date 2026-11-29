<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\Lists\ListAddress;
use Dom\HTMLDocument;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * An app's page, which is its form (docs/design.md API-14, ADM-1, D317): the list of apps leads to each with
 * its address and the page steps through it (readClientNeighbors); Save sends the name and the return
 * addresses as the old form did, with the tag the page was drawn with, and nothing for a form sent as drawn;
 * a refusal keeps what was typed; the dialog that confirms it is you stands over the page and the form sent
 * again keeps where the page was opened from; and Remove the app sends its tag once and goes on to where the
 * page was opened from, never to a place the page does not believe.
 */
final class AppPageTest extends AdminScreenTestCase
{
    /** Every permission of apps. */
    private const array MANAGES = ['system.client.view', 'system.client.create', 'system.client.delete', 'system.client.edit'];

    /**
     * An app's place in the list as the API answers it: second of three.
     *
     * @return array<string, mixed>
     */
    private static function neighbors(): array
    {
        return [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => A::id('newer'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Newer app'],
            'next' => ['id' => A::id('older'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Older app'],
            'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ];
    }

    public function test_the_list_leads_to_each_app_with_its_address_and_the_page_steps_through_it(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->api->answer('GET', '/api/v1/clients', 200, A::list([A::client('app', 'Sample app')]));
        $this->api->answer('GET', '/api/v1/clients/'.A::id('app'), 200, A::client('app', 'Sample app'));
        $this->api->answer('GET', '/api/v1/clients/'.A::id('app').'/neighbors', 200, self::neighbors());
        $kept = ListAddress::FIELD.'='.rawurlencode('/admin/clients');

        $list = (string) $this->get('/admin/clients')->assertOk()->getContent();
        $html = (string) $this->get('/admin/clients/'.A::id('app').'?'.$kept)->assertOk()->getContent();

        $this->assertStringContainsString('href="'.url('/admin/clients/'.A::id('app')).'?'.$kept.'">Sample app</a>', $list, 'A row leads to the app\'s page with the list\'s address.');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/clients/'.A::id('app').'/neighbors'));
        $head = InPlace::part($html, 'clientHead');
        $this->assertStringContainsString('href="'.url('/admin/clients/'.A::id('newer')).'?'.$kept.'" rel="prev"', $head);
        $this->assertStringContainsString('href="'.url('/admin/clients/'.A::id('older')).'?'.$kept.'" rel="next"', $head);
        $this->assertStringContainsString('2 of 3', $head);
        $this->assertStringContainsString('action="'.url('/admin/clients/'.A::id('app')).'?'.$kept.'"', $head, 'Remove keeps where the page was opened from.');
        $this->assertStringContainsString('action="'.url('/admin/clients/'.A::id('app')).'?'.$kept.'"', InPlace::part($html, 'clientDetails'), 'Save keeps where the page was opened from.');
    }

    public function test_save_sends_the_name_and_the_addresses_with_the_pages_tag_and_a_form_sent_as_drawn_sends_nothing(): void
    {
        $this->signInHolding(self::MANAGES);
        $clientId = A::id('app');
        $this->api->answer('GET', '/api/v1/clients/'.$clientId, 200, A::client('app', 'Sample app', ['https://app.example.org/a', 'https://app.example.org/b']));
        $drawn = self::fieldsOf((string) $this->get('/admin/clients/'.$clientId)->assertOk()->getContent());

        $this->patch('/admin/clients/'.$clientId, $drawn)->assertRedirect('/admin/clients/'.$clientId)->assertSessionHas(AdminFeedback::DONE, 'Nothing was changed.');
        $this->assertCount(0, $this->api->callsTo('PATCH', '/api/v1/clients/'.$clientId));

        $this->api->answer('PATCH', '/api/v1/clients/'.$clientId, 200, A::client('app', 'Renamed app'));
        $this->patch('/admin/clients/'.$clientId, ['name' => 'Renamed app', 'secret' => 'chosen', 'grantTypes' => 'password'] + $drawn)->assertRedirect('/admin/clients/'.$clientId)->assertSessionHas(AdminFeedback::DONE, 'The app was saved.');

        $sent = $this->api->callsTo('PATCH', '/api/v1/clients/'.$clientId);
        $this->assertCount(1, $sent);
        $this->assertSame(['name' => 'Renamed app', 'returnAddresses' => ['https://app.example.org/a', 'https://app.example.org/b']], $sent[0]['body'], 'The name and the addresses, as the old form sent them, and nothing a tampered form adds.');
        $this->assertSame(self::SAMPLE_TAG, $sent[0]['headers']['If-Match'] ?? null);
    }

    public function test_a_refusal_comes_back_to_the_page_with_what_was_typed(): void
    {
        $this->signInHolding(self::MANAGES);
        $clientId = A::id('app');
        $this->api->answer('GET', '/api/v1/clients/'.$clientId, 200, A::client('app', 'Sample app'));
        $this->api->answer('PATCH', '/api/v1/clients/'.$clientId, 400, A::refusal('malformed', 'The client could not be changed.', ['returnAddresses.0' => 'This is not an https address.']));

        $this->from('/admin/clients/'.$clientId)->patch('/admin/clients/'.$clientId, ['name' => 'Sample app', 'returnAddresses' => 'http://app.example.org/back', 'etag' => self::SAMPLE_TAG, 'drawnName' => 'Sample app'])
            ->assertRedirect('/admin/clients/'.$clientId);
        $details = InPlace::part((string) $this->get('/admin/clients/'.$clientId)->assertOk()->getContent(), 'clientDetails');

        $this->assertStringContainsString('This is not an https address.', $details);
        $this->assertStringContainsString('>http://app.example.org/back</textarea>', $details);
    }

    public function test_the_dialog_stands_over_the_page_and_the_form_sent_again_keeps_where_the_page_was_opened_from(): void
    {
        $this->signInHolding(self::MANAGES);
        $clientId = A::id('app');
        $page = '/admin/clients/'.$clientId.'?'.ListAddress::FIELD.'='.rawurlencode('/admin/clients');
        $this->api->answer('GET', '/api/v1/clients/'.$clientId, 200, A::client('app', 'Sample app'));
        $this->api->fallback('GET', '/api/v1/clients/'.$clientId.'/neighbors', 200, self::neighbors());
        $drawn = self::fieldsOf((string) $this->get($page)->assertOk()->getContent());
        $this->api->answer('PATCH', '/api/v1/clients/'.$clientId, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('PATCH', '/api/v1/clients/'.$clientId, 200, A::client('app', 'Renamed app'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->answer('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);

        $this->from(url($page))->patch($page, ['name' => 'Renamed app'] + $drawn)->assertRedirect(url($page));
        $dialog = app(Reauthentications::class)->dialogFor('/admin/clients/'.$clientId);
        $this->assertNotNull($dialog, 'The dialog stands over the app\'s page.');
        $this->assertSame(['operationId' => 'changeClient', 'pathParameters' => ['clientId' => $clientId]], $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body']);
        $again = $this->from(url($page))->patch($dialog->sendTo, [Reauthentications::STATE_FIELD => $dialog->state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456']);

        $again->assertRedirect(url($page))->assertSessionHas(AdminFeedback::DONE, 'The app was saved.');
        $sent = $this->api->callsTo('PATCH', '/api/v1/clients/'.$clientId);
        $this->assertCount(2, $sent);
        $this->assertSame($sent[0]['body'], $sent[1]['body'], 'The form is sent again as it was typed.');
    }

    public function test_remove_sends_its_tag_once_and_goes_on_to_where_the_page_was_opened_from_and_never_elsewhere(): void
    {
        $this->signInHolding(self::MANAGES);
        $clientId = A::id('app');
        $this->api->answer('DELETE', '/api/v1/clients/'.$clientId, 204, null);
        $this->api->answer('DELETE', '/api/v1/clients/'.$clientId, 204, null);

        $this->delete('/admin/clients/'.$clientId.'?'.ListAddress::FIELD.'='.rawurlencode('/admin/clients?cursor=abc'), ['etag' => self::SAMPLE_TAG])
            ->assertRedirect(url('/admin/clients?cursor=abc'))->assertSessionHas(AdminFeedback::DONE, 'The app was removed.');
        $this->delete('/admin/clients/'.$clientId.'?'.ListAddress::FIELD.'='.rawurlencode('https://elsewhere.example/admin/clients'), ['etag' => self::SAMPLE_TAG])
            ->assertRedirect(url('/admin/clients'));

        $sent = $this->api->callsTo('DELETE', '/api/v1/clients/'.$clientId);
        $this->assertCount(2, $sent, 'Each press sends one call.');
        $this->assertSame(self::SAMPLE_TAG, $sent[0]['headers']['If-Match'] ?? null);
    }

    /**
     * What the page's form sends as it is drawn, as a browser sends it: each field that is not disabled, and a
     * text area's line breaks as two characters.
     *
     * @param  string  $html  The page.
     * @return array<string, mixed>
     */
    private static function fieldsOf(string $html): array
    {
        $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('form[data-testid="clientForm"]');
        self::assertNotNull($form, 'The page draws the form.');
        $pairs = [];
        foreach ($form->querySelectorAll('input, textarea') as $field) {
            if (! $field->hasAttribute('name') || in_array($field->getAttribute('name'), ['_method', '_token'], true) || $field->hasAttribute('disabled') || $field->closest('fieldset[disabled]') !== null) {
                continue;
            }
            $value = $field->tagName === 'TEXTAREA' ? str_replace("\n", "\r\n", (string) $field->textContent) : (string) ($field->getAttribute('value') ?? '');
            $pairs[] = rawurlencode((string) $field->getAttribute('name')).'='.rawurlencode($value);
        }
        parse_str(implode('&', $pairs), $fields);

        /** @var array<string, mixed> $fields Each field by its name, as PHP reads a form. */
        return $fields;
    }
}
