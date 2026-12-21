<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\ActorContext;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Http\Requests\Messages\ChangePersonNotificationPreferenceRequest;
use App\Http\Requests\PagedListRequest;
use App\Services\SignIn\SigningKeys;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;
use Database\Fixtures\CallerFixture;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\FakeActorContext;

/**
 * What a person chooses about their notifications, on the real permission function (docs/design.md
 * NTF-3, PRM-15, SEC-10): a member signed in through the sign-in part's fixture reaches their own choices
 * and their own consent by the relationship `own`, a notification in their path included, and another
 * member's are answered as a person who does not exist.
 */
final class NotificationChoicesRealPermissionsTest extends ApiTestCase
{
    private CallerFixture $callers;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
        $this->callers = $this->app->make(CallerFixture::class);
    }

    /**
     * Call an operation, each call as a request of its own: Passport keeps what it found for the rest of
     * a request, and the input step would hand the next call the form request it bound.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        Once::flush();
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
        foreach ([PagedListRequest::class, ChangePersonNotificationPreferenceRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    public function test_a_member_changes_their_own_choice_and_reads_their_consent_and_another_members_are_refused(): void
    {
        $key = 'test.realChoice'.ucfirst(strtr(bin2hex(random_bytes(6)), '0123456789', 'ghijklmnop'));
        $this->app->make(NotificationCatalogue::class)->declare(new NotificationEntry(
            key: $key,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            group: NotificationGroup::MembershipAndAccount,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: true,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long('About {name}', 'Hello {name}.'), Wording::short('Hello {name}.')],
            samples: ['name' => 'Sample Person'],
        ));
        $member = $this->callers->signedIn();
        $other = $this->callers->signedIn();
        $own = "/api/v1/people/{$member['person']->public_id}";
        $theirs = "/api/v1/people/{$other['person']->public_id}";

        $changed = $this->callOperation('PUT', "{$own}/notificationPreferences/{$key}", ['channels' => ['chatDirectMessage']], $this->withRowTagOf("{$own}/notificationPreferences?limit=200", 'notificationKey', $key, $member['headers']));
        $listed = $this->callOperation('GET', "{$own}/notificationPreferences?limit=200", headers: $member['headers']);
        $consent = $this->callOperation('GET', "{$own}/textConsent", headers: $member['headers']);
        $notTheirs = $this->callOperation('PUT', "{$theirs}/notificationPreferences/{$key}", ['channels' => ['email']], $member['headers']);
        $notTheirsConsent = $this->callOperation('GET', "{$theirs}/textConsent", headers: $member['headers']);

        $changed->assertStatus(200)->assertJsonPath('chosenChannels', ['chatDirectMessage']);
        $this->assertSame(['chatDirectMessage'], array_column((array) $listed->assertStatus(200)->json('items'), 'chosenChannels', 'notificationKey')[$key]);
        $consent->assertStatus(200)->assertJsonPath('consented', false);
        $notTheirs->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $notTheirsConsent->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }
}
