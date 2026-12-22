<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\Http\Controllers\Kit\ShowPermissionParts;
use App\Support\Kit\PermissionSamples;
use Illuminate\Support\Facades\Http;
use Tests\Support\InPlace;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The kit's page of the permissions (/components/permissions): the component in each mode, drawn from the
 * kit's sample catalogues (resources/kit/permissionsSample.json), and the address its sample form sends to,
 * which answers the list it was sent.
 */
final class KitPermissionsTest extends TestCase
{
    private const string ORGANIZATION = '/api/v1/organization';

    private ScriptedApi $api;

    public function test_the_page_answers_and_draws_the_component_in_each_mode_with_the_events_roles_counts(): void
    {
        $html = (string) $this->get('/components/permissions')->assertOk()->getContent();

        foreach (['form', 'catalogue', 'held', 'key'] as $mode) {
            $this->assertStringContainsString('data-mh-perms-mode="'.$mode.'"', $html, $mode);
        }
        $this->assertStringContainsString('id="permsCertification" data-mh-perms data-mh-perms-mode="form"', $html);
        $this->assertStringContainsString('data-testid="permsFormCount-events">64 of 70</span>', $html);
        $this->assertStringContainsString('<script src="/assets/permissions.js?v=', $html);
        $this->assertStringContainsString('From Treasurer', $html);
        $this->assertStringContainsString('mh-perms__mark--unusable', $html);
        $this->assertStringContainsString('data-testid="permsFormBuiltIn-people"', $html);
        $this->assertStringContainsString('data-testid="permsFormBuiltIn-registrations"', $html);
    }

    public function test_every_input_the_page_sends_is_a_key_labelled_by_that_keys_words_in_the_sample(): void
    {
        $html = (string) $this->get('/components/permissions')->assertOk()->getContent();
        $sample = json_decode((string) file_get_contents(resource_path(PermissionSamples::FILE)), true, 32, JSON_THROW_ON_ERROR);
        $this->assertIsArray($sample);
        $permissions = $sample['permissions'];
        $this->assertIsArray($permissions);

        $document = new \DOMDocument;
        $document->loadHTML($html, LIBXML_NOERROR);
        $path = new \DOMXPath($document);
        $boxes = 0;
        foreach ($path->query('//input[@name="'.ShowPermissionParts::FIELD.'[]"]') ?: [] as $input) {
            $this->assertInstanceOf(\DOMElement::class, $input);
            $key = $input->getAttribute('value');
            $this->assertIsArray($permissions[$key] ?? null, 'An input sends a value that is no key: '.$key);
            if ($input->getAttribute('type') === 'hidden') {
                continue;
            }
            $label = $path->query('//label[@for="'.$input->getAttribute('id').'"]');
            $this->assertNotFalse($label);
            $this->assertSame(1, $label->length, $key);
            $this->assertSame($permissions[$key]['words'], trim($this->textOf($label->item(0))), $key);
            $boxes++;
        }
        $this->assertSame(2 * 99, $boxes, 'Two forms, each with every single permission of the sample and All permissions.');
    }

    public function test_the_sample_form_answers_the_list_it_was_sent_in_place_and_as_a_page(): void
    {
        $sent = ['members.person.view', 'events.session.publish'];
        $page = route('kit.permissions');

        $this->post('/components/permissions', [ShowPermissionParts::FIELD => $sent])->assertRedirect($page);
        $html = (string) $this->get('/components/permissions')->assertOk()->getContent();
        $part = InPlace::part($html, ShowPermissionParts::SENT);
        $this->assertStringContainsString('The form sent 2 permissions.', $part);
        $this->assertStringContainsString('<code>events.session.publish</code>', $part);

        $this->withServerVariables(InPlace::pressed(ShowPermissionParts::SENT, $page))->post('/components/permissions', [ShowPermissionParts::FIELD => ['members.person.view']]);
        $this->assertStringContainsString('The form sent 1 permission.', InPlace::part((string) $this->withHeaders(InPlace::read(ShowPermissionParts::SENT))->get('/components/permissions')->getContent(), ShowPermissionParts::SENT));
    }

    /**
     * The text of a label found; empty where none was.
     *
     * @param  \DOMNode|\DOMNameSpaceNode|null  $label  The label.
     */
    private function textOf(\DOMNode|\DOMNameSpaceNode|null $label): string
    {
        return $label instanceof \DOMElement ? $label->textContent : '';
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new ScriptedApi;
        $this->api->always('GET', self::ORGANIZATION, 200, ['etag' => '"rbc9e003a3d000f9cf73add6e187393ea"', 'name' => 'Sample organization', 'timeZone' => 'America/Chicago', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'aboutMembership' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'challengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization']);
        $this->app->instance(ApiTransport::class, $this->api);
        Http::preventStrayRequests();
    }
}
