<?php

declare(strict_types=1);

namespace Tests\Feature\LegacySubscriptions;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Integrations\SubscriptionReportType;
use App\Enums\Memberships\PlanTerm;
use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\LegacySubscriptions\LegacySubscriptionPayments;
use App\Services\LegacySubscriptions\LegacySubscriptionReportTaker;
use App\Services\LegacySubscriptions\LegacySubscriptions;
use App\Services\People\SignInAddressService;
use App\Support\Memberships\Money;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\FakePaymentPlugin;
use Tests\Support\Integrations\FakeWebhookReceiver;

/**
 * The base of the legacy subscriptions part's tests, on the billing schedule's: a member with a paid membership and a
 * sign-in address, and a report of their subscription sent through the plugin's door as the fake payment company sends
 * it and worked by the real worker of incoming calls.
 */
abstract class LegacySubscriptionsTestCase extends BillingTestCase
{
    /** The secret the fake's calls are signed with, as the payments part's base sets it. */
    protected const string CALL_SECRET = 'payment-call-secret';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([LegacySubscriptions::class, LegacySubscriptionPayments::class, LegacySubscriptionReportTaker::class] as $service) {
            $this->app->forgetInstance($service);
        }
    }

    /**
     * A member who signs in with an address of their own, holding a membership paid here up to yesterday
     * on a monthly plan, with no saved method: the subscription at the payment company is how they pay.
     *
     * @param  int  $price  The plan's price, in minor units.
     * @param  ?string  $name  Their name; a made-up one when null.
     * @return array{person: Person, membership: Membership, email: string, today: string}
     */
    protected function member(int $price = 2500, ?string $name = null): array
    {
        $today = $this->billingToday();
        $person = $this->payer(null, $name);
        $email = 'legacy-'.$this->ids->next()->value.'@example.org';
        $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(SignInAddressService::class)->changeOwnAddress($person, $email)));
        $membership = $this->paidMembership($person, $this->planOf(PlanTerm::Monthly, $price), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));

        return ['person' => $person, 'membership' => $membership, 'email' => $email, 'today' => $today];
    }

    /**
     * A report of a payment received.
     *
     * @param  string  $subscriptionKey  The company's id for the subscription.
     * @param  string  $paymentReference  The company's id for the payment.
     * @param  int  $amount  How much, in minor units.
     * @param  ?string  $email  The payer's email address.
     * @param  ?\DateTimeImmutable  $at  When; now when null.
     */
    protected function paymentReport(string $subscriptionKey, string $paymentReference, int $amount, ?string $email, ?\DateTimeImmutable $at = null): SubscriptionReport
    {
        return new SubscriptionReport(SubscriptionReportType::PaymentReceived, $subscriptionKey, $at ?? $this->app->make(ClockInterface::class)->now(), $paymentReference, 'Completed', new Money($amount, self::CURRENCY), 1, $email);
    }

    /**
     * Send a report through the plugin's door, as the company sends it, under a call id of its own, and
     * work the calls as the worker does.
     *
     * @param  SubscriptionReport  $report  The report.
     * @param  ?string  $callId  The call's own id; a fresh one when null.
     */
    protected function send(SubscriptionReport $report, ?string $callId = null): void
    {
        $body = FakePaymentPlugin::subscriptionCallBody($callId ?? 'call-'.$this->ids->next()->value, $report);
        $server = $this->transformHeadersToServerVars(FakeWebhookReceiver::signatureHeaders(self::CALL_SECRET, $body, $this->app->make(ClockInterface::class)->now()->getTimestamp()));
        $server['CONTENT_TYPE'] = 'application/json';
        $this->call('POST', '/api/v1/plugins/'.$this->plugin->id->value.'/incomingWebhooks', [], [], [], $server, $body)->assertStatus(204);
        $this->workCalls();
    }

    /**
     * Work the jobs pushed for the plugin's calls, as a worker would, oldest first.
     */
    protected function workCalls(): void
    {
        foreach (DB::table('jobs')->orderBy('id')->get(['id', 'payload']) as $row) {
            $payload = json_decode((string) $row->payload, true);
            $command = is_array($payload) && is_array($payload['data'] ?? null) && is_string($payload['data']['command'] ?? null) ? unserialize($payload['data']['command']) : null;
            if (! $command instanceof WorkIncomingWebhooks || $command->pluginId !== $this->plugin->id->value) {
                continue;
            }
            DB::table('jobs')->where('id', $row->id)->delete();
            $this->app->make(ActorContext::class)->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), fn (): mixed => $this->app->call([$command, 'handle']));
        }
    }

    /**
     * The subscription on record by the company's id, failing where there is none.
     *
     * @param  string  $subscriptionKey  The company's id for it.
     */
    protected function subscription(string $subscriptionKey): LegacySubscription
    {
        return $this->stored(LegacySubscription::class)->where('plugin_id', $this->plugin->recordId)->where('provider_reference', $subscriptionKey)->sole();
    }

    /**
     * The membership's last day paid for, now.
     *
     * @param  Membership  $membership  The membership.
     */
    protected function paidThrough(Membership $membership): ?string
    {
        return $this->app->make(MembershipStatuses::class)->getDetailsByMembership([$membership])[$membership->id]->paidThrough();
    }

    /**
     * The item of the task list of unmatched payments about one record; null where there is none.
     *
     * @param  string  $recordId  The record's public id.
     */
    protected function unmatchedItem(string $recordId): ?TaskDetails
    {
        $taskList = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::PaymentsWithNoMember);
        $this->assertNotNull($taskList);

        foreach ($taskList->reader()->list() as $item) {
            if ($item->recordId->value === $recordId) {
                return $item;
            }
        }

        return null;
    }
}
