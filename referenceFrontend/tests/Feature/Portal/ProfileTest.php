<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * The portal's profile (App\Http\Controllers\Portal\Profile): one's own contact details and emergency
 * contact, a child's guardians, and a guardian keeping each child's details (docs/design.md POR-9, D186,
 * W-87).
 */
final class ProfileTest extends PortalTestCase
{
    public function test_the_profile_shows_the_persons_details_in_a_form(): void
    {
        $this->signInAsMember();

        $response = $this->get('/portal/profile');

        self::assertPortalPage($response);
        $response->assertSee('data-testid="detailsForm"', false);
        $response->assertSee('value="member@example.org"', false)->assertSee('value="+15555550100"', false);
        $response->assertSee('value="1 Sample Street"', false)->assertSee('value="Sample Contact"', false)->assertSee('value="Friend"', false);
        $response->assertSee('name="_method" value="PATCH"', false);
        $response->assertDontSee('data-testid="guardians"', false)->assertDontSee('data-testid="children"', false);
    }

    public function test_saving_sends_every_part_as_typed_and_says_so(): void
    {
        $this->signInAsMember();
        $this->api->answer('PATCH', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId));

        $response = $this->from('/portal/profile')->patch('/portal/profile', [
            'email' => 'new@example.org',
            'phone' => '',
            'postalAddress' => ['lines' => ['2 New Street', '', ''], 'city' => 'New City', 'region' => 'New Region', 'postalCode' => '11111', 'country' => 'US'],
            'emergencyContact' => ['name' => 'New Contact', 'phone' => '+15555550111', 'relationship' => ''],
        ]);

        $response->assertRedirect('http://localhost/portal/profile');
        $this->assertSame([
            'email' => 'new@example.org',
            'phone' => null,
            'postalAddress' => ['lines' => ['2 New Street'], 'city' => 'New City', 'region' => 'New Region', 'postalCode' => '11111', 'country' => 'US'],
            'emergencyContact' => ['name' => 'New Contact', 'phone' => '+15555550111'],
        ], $this->api->callsTo('PATCH', '/api/v1/people/'.$this->personId)[0]['body']);
        $this->get('/portal/profile')->assertSee('data-testid="done"', false)->assertSee('Your details were saved.');
    }

    public function test_a_refusal_comes_back_to_the_form_in_the_apis_words_with_the_field_marked(): void
    {
        $this->signInAsMember();
        $this->api->answer('PATCH', '/api/v1/people/'.$this->personId, 400, A::refusal('malformed', 'Some of what was entered needs another look.', ['email' => 'This is not an email address.']));

        $response = $this->from('/portal/profile')->patch('/portal/profile', ['email' => 'not an address', 'phone' => '+15555550100']);

        $response->assertRedirect('http://localhost/portal/profile');
        $page = $this->get('/portal/profile');
        self::assertPortalPage($page);
        $page->assertSee('Some of what was entered needs another look.')->assertSee('This is not an email address.');
        $page->assertDontSee('A developer\'s message the page never shows.');
        $page->assertSee('value="not an address"', false);
        $this->assertMatchesRegularExpression('/<input type="email" class="form-control is-invalid" id="details-email"/', (string) $page->getContent());
    }

    public function test_details_the_import_source_keeps_are_shown_and_not_offered_to_change(): void
    {
        $this->signInAsMember(['inChargeElsewhere' => true]);

        $response = $this->get('/portal/profile');

        $response->assertOk()->assertSee('data-testid="detailsElsewhere"', false)->assertSee('member@example.org');
        $response->assertDontSee('data-testid="detailsForm"', false);
    }

    public function test_a_child_sees_their_guardians_with_how_to_reach_each(): void
    {
        $this->signInAsMember(['guardians' => [['id' => A::id('guardian'), 'name' => 'Sample Guardian', 'email' => 'guardian@example.org', 'phone' => '+15555550123']]]);

        $response = $this->get('/portal/profile');

        $response->assertOk()->assertSee('data-testid="guardians"', false)->assertSee('Sample Guardian');
        $response->assertSee('href="mailto:guardian@example.org"', false)->assertSee('href="tel:+15555550123"', false);
    }

    public function test_a_guardian_sees_their_children_each_linked_to_their_page(): void
    {
        $child = A::id('child');
        $this->signInAsMember(['guardianOf' => [['id' => $child, 'name' => 'Sample Child']]]);

        $this->get('/portal/profile')->assertOk()->assertSee('data-testid="children"', false)
            ->assertSee('href="http://localhost/portal/profile/children/'.$child.'"', false)->assertSee('Sample Child');
    }

    public function test_a_guardian_keeps_their_childs_details(): void
    {
        $child = A::id('child');
        $this->signInAsMember(['guardianOf' => [['id' => $child, 'name' => 'Sample Child']]]);
        $this->api->answer('GET', '/api/v1/people/'.$child, 200, self::personAnswer($child, ['name' => 'Sample Child', 'phone' => '+15555550142']));
        $this->api->answer('PATCH', '/api/v1/people/'.$child, 200, self::personAnswer($child, ['name' => 'Sample Child']));

        $page = $this->get('/portal/profile/children/'.$child);
        self::assertPortalPage($page);
        $page->assertSee('Sample Child')->assertSee('value="+15555550142"', false)->assertSee('data-testid="childDetailsForm"', false);
        $page->assertSee('What they are to your child');

        $saved = $this->from('/portal/profile/children/'.$child)->patch('/portal/profile/children/'.$child, ['phone' => '+15555550143']);

        $saved->assertRedirect('http://localhost/portal/profile/children/'.$child);
        $this->assertSame(['email' => null, 'phone' => '+15555550143', 'postalAddress' => null, 'emergencyContact' => null], $this->api->callsTo('PATCH', '/api/v1/people/'.$child)[0]['body']);
        $this->get('/portal/profile/children/'.$child)->assertSee('Their details were saved.');
    }

    public function test_a_person_who_is_not_ones_child_is_not_found_and_the_api_is_not_asked(): void
    {
        $other = A::id('other');
        $this->signInAsMember(['guardianOf' => [['id' => A::id('child'), 'name' => 'Sample Child']]]);

        $page = $this->get('/portal/profile/children/'.$other);
        $change = $this->patch('/portal/profile/children/'.$other, ['phone' => '+15555550143']);

        self::assertPortalPage($page, 404);
        $page->assertSee('There is no such person among your children.');
        $change->assertNotFound();
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$other));
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/people/'.$other));
    }

    public function test_a_childs_record_the_api_refuses_is_shown_in_its_words(): void
    {
        $child = A::id('child');
        $this->signInAsMember(['guardianOf' => [['id' => $child, 'name' => 'Sample Child']]]);
        $this->api->answer('GET', '/api/v1/people/'.$child, 404, A::refusal('notFound', 'There is no such person.'));

        $page = $this->get('/portal/profile/children/'.$child);

        self::assertPortalPage($page, 404);
        $page->assertSee('There is no such person.');
    }

    public function test_a_refused_own_record_is_the_apis_refusal_page(): void
    {
        $this->signInHolding([]);
        $this->api->answer('GET', '/api/v1/people/'.$this->personId, 403, A::refusal('scopeExcludes', 'This sign-in cannot read your profile.'));

        $page = $this->get('/portal/profile');

        self::assertPortalPage($page, 403);
        $page->assertSee('This sign-in cannot read your profile.');
    }
}
