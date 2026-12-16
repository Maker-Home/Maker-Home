<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Services\Admin\AdminFeedback;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The admin's presses on another person's sign-ins (docs/design.md SEC-21, API-18, SEC-61, D188): resetting
 * another person's second factor from that person's page, which has no page of its own (D238), and the API's
 * refusals in its words. A person's own sessions and tokens are the portal's Security page alone.
 */
final class SessionsScreensTest extends AdminScreenTestCase
{
    public function test_no_view_says_a_token_or_a_key_is_kept_from_roles_money_or_others_records(): void
    {
        $old = ['act as you', 'only your own records', 'own records, never', 'cannot use your admin roles', 'cannot pay for anything', 'never what your roles', 'People only', 'for a person only', 'only to people', 'You can only give a key permissions you have yourself'];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS));
        $found = [];
        foreach ($files as $file) {
            if (! $file instanceof \SplFileInfo || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $text = (string) file_get_contents($file->getPathname());
            foreach ($old as $phrase) {
                if (stripos($text, $phrase) !== false) {
                    $found[] = $file->getFilename().': '.$phrase;
                }
            }
        }

        $this->assertSame([], $found);
    }

    public function test_a_reset_made_from_a_persons_page_through_a_reauthentication_leads_back_to_that_page(): void
    {
        $this->signInHolding(['members.secondFactor.reset', 'members.person.view', 'members.personPhoto.view']);
        $personId = A::id('sam');
        $page = '/admin/people/'.$personId;

        $response = $this->sendThroughReauthentication('POST', '/api/v1/people/'.$personId.'/secondFactors/reset', 204, null, $page, 'POST', '/admin/sign-in-sessions/second-factor-resets/'.$personId, [], 'resetSecondFactor', ['personId' => $personId]);

        $response->assertRedirect('http://localhost'.$page)->assertSessionMissing(AdminFeedback::DONE);
    }

    public function test_resetting_ones_own_second_factor_shows_the_apis_refusal_on_ones_own_page(): void
    {
        $this->signInHolding(['members.secondFactor.reset']);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/secondFactors/reset', 422, A::refusal('ownSecondFactor', 'Another system admin resets your second factor.'));
        $page = '/admin/people/'.$this->personId;

        $this->from($page)->post('/admin/sign-in-sessions/second-factor-resets/'.$this->personId)->assertRedirect($page)->assertSessionHas(AdminFeedback::REFUSAL);
        $this->assertSame('Another system admin resets your second factor.', session(AdminFeedback::REFUSAL.'.message'));
    }

    public function test_the_page_that_searched_for_a_person_to_reset_the_admins_own_sign_ins_and_the_list_of_memberships_are_gone(): void
    {
        $this->signInHolding(['members.secondFactor.reset', 'members.person.identify', 'members.personList.view', 'members.membership.view', 'members.referral.view']);

        $this->get('/admin/sign-in-sessions/second-factor-resets?search=Sample')->assertNotFound();
        $this->get('/admin/sign-in-sessions')->assertNotFound();
        $this->get('/admin/memberships')->assertNotFound();
        $this->get('/admin/memberships?status=good')->assertNotFound();
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/memberships'));
    }
}
