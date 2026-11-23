<?php

declare(strict_types=1);

namespace Tests\Feature\MailingLists;

use App\Contracts\People\PersonRecords;
use App\Enums\Integrations\PluginState;
use App\Http\Requests\Links\ExchangeSinglePurposeLinkRequest;
use App\Http\Requests\MailingLists\ChangeAddressSubscriptionsRequest;
use App\Http\Requests\MailingLists\ChangeMailingListRequest;
use App\Http\Requests\MailingLists\ChangePersonSubscriptionRequest;
use App\Http\Requests\MailingLists\CreateMailingListRequest;
use App\Http\Requests\MailingLists\RequestListSubscriptionRequest;
use App\Http\Requests\MailingLists\UnsubscribeOneClickRequest;
use App\Jobs\MailingLists\SendSubscriptionConfirmation;
use App\Models\People\Person;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\MailingLists\SubscriptionLinks;
use App\Support\Integrations\InstalledPlugin;
use App\Support\MailingLists\ListRecipient;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Database\Fixtures\MailingListFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\TestPluginFolders;
use Tests\Support\MailingLists\QueuedJobWithId;
use Tests\Support\Notifications\RecordingTransport;
use Tests\Support\Notifications\TransportOutbox;

/**
 * The base of the mailing lists part's integration and operation tests, on the memberships part's base: a
 * person acting, every setting at its default as values a test can change, real callers and the real
 * permission function over real roles, standing and sets of people, and real single-purpose links,
 * exchanged through their operation. The frontend's address is set, so a link can be made, and each test
 * places an email transport of its own, which keeps what it carries in one outbox.
 */
abstract class MailingListsTestCase extends MembershipsTestCase
{
    /** The frontend's address the links open. */
    protected const string FRONTEND = 'https://members.example.org';

    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [
        RequestListSubscriptionRequest::class, ChangeAddressSubscriptionsRequest::class, ChangePersonSubscriptionRequest::class,
        CreateMailingListRequest::class, ChangeMailingListRequest::class, UnsubscribeOneClickRequest::class, ExchangeSinglePurposeLinkRequest::class,
    ];

    protected MailingListFixture $lists;

    protected TransportOutbox $outbox;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(SystemSettings::FRONTEND_ADDRESS, self::FRONTEND);
        $this->outbox = new TransportOutbox;
        $this->app->instance(TransportOutbox::class, $this->outbox);
        $this->placeTransport();
        $this->lists = $this->app->make(MailingListFixture::class);
    }

    /**
     * Call an operation, as the base class does, forgetting the part's form requests after it.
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
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->forgetFormRequests();

        return $response;
    }

    /**
     * Call an operation with a form as its body, as a mail application does.
     *
     * @param  string  $uri  The path, with its query.
     * @param  string  $form  The form, encoded.
     * @return TestResponse<Response>
     */
    protected function sendForm(string $uri, string $form = 'List-Unsubscribe=One-Click'): TestResponse
    {
        Once::flush();
        $response = $this->callOperationWithBody('POST', $uri, $form, 'application/x-www-form-urlencoded');
        $this->forgetFormRequests();
        $this->actors->actAs(FakeActorContext::person());

        return $response;
    }

    /**
     * The headers of the token a link's secret is exchanged for, through the operation.
     *
     * @param  string  $secret  The secret.
     * @return array<string, string>
     */
    protected function exchanged(string $secret): array
    {
        $response = $this->callOperation('POST', '/api/v1/linkExchanges', ['secret' => $secret])->assertStatus(201);

        return ['Authorization' => 'Bearer '.$response->json('token')];
    }

    /**
     * Ask for an address to join a list through the public operation.
     *
     * @param  string  $listId  The list's public id.
     * @param  string  $address  The address.
     * @param  ?string  $key  The idempotency key; a new one when null.
     * @return TestResponse<Response>
     */
    protected function askToJoin(string $listId, string $address, ?string $key = null): TestResponse
    {
        return $this->callOperationFromRead('POST', "/api/v1/mailingLists/{$listId}/subscriptionRequests", ['address' => $address], ['Idempotency-Key' => $key ?? 'signUp-'.$this->unknownId()->value]);
    }

    /**
     * Run each job a sign-up pushed for a list that is still waiting, as a worker would, and take it off
     * the queue.
     *
     * @param  string  $listId  The list's public id.
     * @return int How many were run.
     */
    protected function runSignUps(string $listId): int
    {
        $run = 0;
        foreach (DB::table('jobs')->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendSubscriptionConfirmation::class]]) : null;
            if (! $job instanceof SendSubscriptionConfirmation || $job->mailingListId !== $listId) {
                continue;
            }
            DB::table('jobs')->where('id', $row->id)->delete();
            $job->setJob(new QueuedJobWithId('job-'.$this->unknownId()->value));
            $this->actors->actingAs(FakeActorContext::job('queuedJob:sendSubscriptionConfirmation'), function () use ($job): bool {
                $this->app->call([$job, 'handle']);

                return true;
            });
            $run++;
        }

        return $run;
    }

    /**
     * The secret of the newest link a sign-up's email carried to an address.
     *
     * @param  string  $address  The address.
     */
    protected function secretSentTo(string $address): string
    {
        $carried = $this->outbox->to($address);
        $this->assertNotSame([], $carried, 'An email went to the address.');
        $last = end($carried);
        $this->assertNotFalse($last);
        $this->assertSame(1, preg_match('#'.preg_quote(self::FRONTEND.SubscriptionLinks::CONFIRM_PATH, '#').'\?secret=([A-Za-z0-9_-]+)#', $last->text, $found), 'The email carries the link.');

        return $found[1] ?? '';
    }

    /**
     * The addresses of some recipients, in their order.
     *
     * @param  list<ListRecipient>  $recipients  The recipients.
     * @return list<string>
     */
    protected function addressesOf(array $recipients): array
    {
        return array_map(static fn (ListRecipient $recipient): string => $recipient->address, $recipients);
    }

    /**
     * Make the address a person's messages go to known to be theirs, as its link's press does.
     *
     * @param  Person  $person  The person.
     * @return string The address, in lower case.
     */
    protected function knownAddress(Person $person): string
    {
        $people = $this->app->make(PersonRecords::class);
        $email = (string) $people->messageEmail($person)?->value;
        $this->assertTrue($people->confirmEmail($person, $email));

        return mb_strtolower($email);
    }

    /**
     * A member in good standing, with the address their messages go to known to be theirs.
     *
     * @return array{0: Person, 1: string} The member and the address.
     */
    protected function knownMember(): array
    {
        $member = $this->stored(Person::class)->whereKey($this->fixture->inGoodStanding()->person_id)->firstOrFail();

        return [$member, $this->knownAddress($member)];
    }

    /**
     * Place an email transport of the test's own and put it in use, as an admin would.
     */
    private function placeTransport(): InstalledPlugin
    {
        $folders = new TestPluginFolders;
        $name = $folders->place(['class' => RecordingTransport::class, 'abilities' => ['carriesEmail'], 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        $this->app->instance(PluginFolders::class, new PluginFolders([$folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $installed = null;
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            $installed = $plugin->name() === $name ? $plugin : $installed;
        }
        $this->assertNotNull($installed);
        $administration = $this->app->make(PluginAdministration::class);
        $plugin = DB::transaction(static fn (): InstalledPlugin|Refusal => $administration->changeState($installed, PluginState::InUse));
        $this->assertInstanceOf(InstalledPlugin::class, $plugin);

        return $plugin;
    }

    /**
     * Forget the form requests a call bound, so the next call binds its own.
     */
    private function forgetFormRequests(): void
    {
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }
    }
}
