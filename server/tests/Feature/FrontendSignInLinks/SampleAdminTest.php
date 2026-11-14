<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Enums\EnvironmentName;
use App\Enums\SignInPages\LinkKind;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInLinks;
use App\Support\Database\RuntimeEnvironment;
use App\Support\SignInPages\SampleAdmin;
use App\Support\SignInPages\SignInPagesNotices;
use Database\Fixtures\SampleAdminFixture;

/**
 * The sample admin of a developer's machine, through a frontend's links (docs/design.md OPS-37, D192):
 * exactly as on the server's pages, the short name is a sign-in with a password and never an address a
 * link is sent to, so a link is asked for the sample address in full; and the sample password is too
 * short to be chosen from a reset link, there as anywhere, so it never becomes a password a link set.
 */
final class SampleAdminTest extends FrontendSignInLinksTestCase
{
    public function test_on_a_developers_machine_a_link_is_asked_for_the_sample_address_in_full_and_never_for_the_short_name(): void
    {
        $this->app->make(SampleAdminFixture::class)->sampleAdmin();
        $this->app->instance(RuntimeEnvironment::class, new RuntimeEnvironment(EnvironmentName::Local));
        $sent = count($this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, SampleAdmin::ADDRESS));

        $short = $this->pass('linkRequests', ['address' => SampleAdmin::SHORT_NAME, 'kind' => 'signIn']);
        $page = $this->browse('POST', '/signIn/link', ['address' => SampleAdmin::SHORT_NAME]);
        $this->assertSame(0, $this->waitingJobs(), 'The page asks no link for the short name either.');
        $full = $this->pass('linkRequests', ['address' => SampleAdmin::ADDRESS, 'kind' => 'signIn']);
        $this->workQueue();

        $short->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['address']]]);
        $this->assertSame(302, $page->getStatusCode());
        $full->assertStatus(202);
        $this->assertCount($sent + 1, $this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, SampleAdmin::ADDRESS));
    }

    public function test_on_a_developers_machine_the_sample_password_is_too_short_to_be_set_from_a_reset_link(): void
    {
        $admin = $this->app->make(SampleAdminFixture::class)->sampleAdmin();
        $this->app->instance(RuntimeEnvironment::class, new RuntimeEnvironment(EnvironmentName::Local));
        $issued = $this->app->make(SignInLinks::class)->issue($admin, LinkKind::Reset);
        $handle = $this->opened(self::secretOf($issued->address));
        $before = count($this->openSessionsOf($admin));

        $refused = $this->pass('newPasswords', ['password' => SampleAdmin::PASSWORD], $handle);

        $refused->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['password']]]);
        $this->assertSame($this->app->make(Passwords::class)->refusalOf($admin, SampleAdmin::PASSWORD), $refused->json('error.fields.password'), 'The words the page says.');
        $this->assertNull($this->linkOf(self::secretOf($issued->address))->used_at);
        $this->assertCount($before, $this->openSessionsOf($admin));
    }
}
