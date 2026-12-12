<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Services\Admin\Reauthentications;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A person whose only reauthentication is an emailed link changes their own password and their own sign-in address
 * (docs/design.md POR-16, SEC-59, R91, D200), walked through the frontend's whole layer with the API
 * scripted as the contract answers: the form's page offers the link, the press sends it, the link lands
 * on the frontend and its page offers Confirm, the press gives the reauthentication and opens the form's page again,
 * and the change is sent from there with no reauthentication given beside it. Nothing typed is kept: the press of
 * the link carries the reauthentication's id alone, the page waits by its address, and neither the link's secret nor
 * the new password is in the session or the log.
 */
final class ReauthenticationByLinkTest extends SignInSecurityTestCase
{
    /** The link's secret, as it arrives in the landing's query. */
    private const string SECRET = 'aSecretOfTheProofsLinkNobodyKeeps01234567';

    /** The new password typed. */
    private const string NEW_PASSWORD = 'aNewPasswordNobodyKeepsAfterALink';

    /**
     * The two forms: the page, where the link is asked from, the change's call, its status, and the
     * fields the form sends.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: int, 5: array<string, string>}>
     */
    public static function forms(): array
    {
        return [
            'the password' => ['/portal/security/password', '/portal/security/password/link', 'PUT', '/password', 204, ['password' => self::NEW_PASSWORD]],
            'the sign-in address' => ['/portal/security/signInAddress', '/portal/security/signInAddress/link', 'POST', '/ownSignInAddressChanges', 202, ['address' => 'new@example.org']],
        ];
    }

    /**
     * @param  string  $page  The form's page.
     * @param  string  $linkPress  Where the link is asked from.
     * @param  string  $method  The change's method.
     * @param  string  $change  The change's path under the person.
     * @param  int  $status  The change's status.
     * @param  array<string, string>  $fields  What the form sends beside the reauthentication.
     */
    #[DataProvider('forms')]
    public function test_a_reauthentication_by_emailed_link_walks_from_the_form_to_the_change(string $page, string $linkPress, string $method, string $change, int $status, array $fields): void
    {
        $this->signInAsMember();
        $this->scriptSecurity(['hasPassword' => false]);
        $this->scriptReauthentication(['emailedLink'], ['passwordInUse' => false]);
        $this->get($page)->assertOk()->assertSee('Email me a link');

        $this->scriptReauthentication(['emailedLink'], ['passwordInUse' => false]);
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/links', 202);
        $this->post($linkPress, ['reauthenticationId' => $this->reauthenticationId])->assertRedirect('http://localhost'.$page);

        $this->api->respond('POST', '/api/v1/frontendReauthentications/openedLinks', 200, ['reauthenticationId' => $this->reauthenticationId, 'action' => 'Change your sign-in.', 'records' => []]);
        $this->get('/confirm/link?secret='.self::SECRET)->assertStatus(303)->assertRedirect(route('confirmLink.opened'));
        $opened = $this->get('/confirm/linkOpened');
        $opened->assertOk()->assertSee('data-testid="reauthentication-action"', false)->assertSee('Change your sign-in.');
        $opened->assertSee('<form method="post" action="/confirm" data-mh-page>', false)->assertSee('name="way" value="emailedLink"', false);
        $this->assertSame(1, preg_match('/name="'.Reauthentications::STATE_FIELD.'" value="([^"]+)"/', (string) $opened->getContent(), $found));
        $state = $found[1] ?? '';

        $this->api->respond('POST', '/api/v1/frontendReauthentications/linkPresses', 200, ['reauthenticationId' => $this->reauthenticationId]);
        $this->post('/confirm', [Reauthentications::STATE_FIELD => $state, 'way' => 'emailedLink'])->assertStatus(303)->assertRedirect($page);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendReauthentications/linkPresses'));

        $this->scriptSecurity(['hasPassword' => false]);
        $this->scriptReauthentication(['emailedLink'], ['passwordInUse' => false]);
        $this->get($page)->assertOk();

        $this->api->respond($method, '/api/v1/people/'.$this->personId.$change, $status);
        $this->post($page, ['reauthenticationId' => $this->reauthenticationId, 'ways' => ['emailedLink'], ...$fields])->assertRedirect('http://localhost/portal/security/signIn');

        $sent = $this->api->callsTo($method, '/api/v1/people/'.$this->personId.$change);
        $this->assertCount(1, $sent);
        $this->assertSame($fields, $sent[0]['body']);
        $this->assertKeptNowhere([self::SECRET, self::NEW_PASSWORD]);
    }

    public function test_the_link_for_a_page_that_asks_its_own_reauthentication_keeps_nothing_of_its_form(): void
    {
        $this->signInAsMember();
        $this->scriptReauthentication(['emailedLink'], ['passwordInUse' => false]);
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/links', 202);

        $this->post('/portal/security/password/link', ['reauthenticationId' => $this->reauthenticationId, 'password' => self::NEW_PASSWORD]);

        $waiting = $this->app['session.store']->get(Reauthentications::SESSION_KEY);
        $this->assertIsArray($waiting);
        $this->assertCount(1, $waiting);
        $kept = array_values($waiting)[0];
        $this->assertSame(['GET', '/portal/security/password', [], $this->reauthenticationId], [$kept['method'], $kept['path'], $kept['input'], $kept['reauthenticationId']]);
        $this->assertKeptNowhere([self::NEW_PASSWORD]);
    }
}
