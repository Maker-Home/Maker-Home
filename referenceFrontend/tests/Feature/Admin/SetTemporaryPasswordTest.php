<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Services\Admin\AdminFeedback;
use Illuminate\Contracts\Session\Session;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * Set temporary password, from a person's page (docs/design.md SEC-69, ADM-2): the press goes through the
 * dialog that confirms it is you, and its answer is a whole page that shows the password once and keeps it
 * nowhere; a refusal leads back to the person's page in the server's words.
 */
final class SetTemporaryPasswordTest extends AdminScreenTestCase
{
    private const string PASSWORD = 'k7mtw3hzr9cxv2pq';

    public function test_a_press_through_a_reauthentication_shows_the_password_once_on_a_page_of_its_own_and_keeps_it_nowhere(): void
    {
        $this->signInHolding(['members.person.setTemporaryPassword', 'members.person.view', 'members.personPhoto.view']);
        $personId = A::id('sam');
        $page = '/admin/people/'.$personId;
        $this->api->respond('GET', '/api/v1/people/'.$personId, 200, A::person('sam', 'Sam Sample'));

        $response = $this->sendThroughReauthentication('POST', '/api/v1/people/'.$personId.'/setTemporaryPassword', 200, ['password' => self::PASSWORD, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 7 * 86_400)], $page, 'POST', '/admin/sign-in-sessions/temporary-passwords/'.$personId, [], 'setTemporaryPassword', ['personId' => $personId]);

        $response->assertOk()->assertSee('Temporary password')->assertSee('Sam Sample')->assertSee('It is shown this once and never again.')
            ->assertSee('value="'.self::PASSWORD.'"', false)->assertSee('data-testid="passwordEnds"', false)->assertSee('Back to the person');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString(self::PASSWORD, (string) json_encode($this->app->make(Session::class)->all()), 'The password is kept nowhere.');
    }

    public function test_a_refusal_leads_back_to_the_persons_page_in_the_servers_words(): void
    {
        $this->signInHolding(['members.person.setTemporaryPassword', 'members.person.view']);
        $personId = A::id('sam');
        $this->api->respond('POST', '/api/v1/people/'.$personId.'/setTemporaryPassword', 403, A::refusal('roleHolder', 'This person has admin permissions, so a system admin sets their temporary password.'));
        $page = '/admin/people/'.$personId;

        $this->from($page)->post('/admin/sign-in-sessions/temporary-passwords/'.$personId)->assertRedirect($page)->assertSessionHas(AdminFeedback::REFUSAL);
        $this->assertSame('This person has admin permissions, so a system admin sets their temporary password.', session(AdminFeedback::REFUSAL.'.message'));
    }
}
