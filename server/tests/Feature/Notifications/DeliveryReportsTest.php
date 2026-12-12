<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Capabilities\DeliveryReports;
use App\Contracts\Notifications\SuppressionList;
use App\Enums\Catalogue\HookName;
use App\Enums\Integrations\DeliveryReportType;
use App\Enums\People\SuppressionReason;
use App\Services\Notifications\DeliveryReportService;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * What a transport's bounce or complaint does (docs/design.md MSG-6, NTF-6): the message is marked and
 * the hook announced; a hard bounce or a complaint puts the address on the do-not-send list, so the next
 * send tries the next channel; a passing bounce lists nothing; a report taken twice does nothing more.
 */
final class DeliveryReportsTest extends NotificationsTestCase
{
    public function test_the_part_takes_the_delivery_reports_in_place_of_the_stand_in(): void
    {
        $this->assertInstanceOf(DeliveryReportService::class, $this->app->make(DeliveryReports::class));
    }

    public function test_a_hard_bounce_marks_the_message_lists_the_address_and_announces_the_hook(): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $person = $this->people->person();
        $account = $this->tieChat($person, $chat);
        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));
        $message = $this->messagesOf($person)[0];
        $email = $this->emailOf($person);

        $this->report((string) $message->external_message_ref, $email, DeliveryReportType::Bounced, true);
        $this->report((string) $message->external_message_ref, $email, DeliveryReportType::Bounced, true);

        $this->assertSame([['email', 'bounced']], $this->channelStates($person));
        $this->assertSame(SuppressionReason::Bounced, $this->app->make(SuppressionList::class)->getReason(strtoupper($email)));
        $bounced = array_values(array_filter($this->hooks->announced, static fn (array $hook): bool => $hook[0] === HookName::MessageBounced));
        $this->assertCount(1, $bounced, 'Taken twice, it is announced once.');
        $this->assertSame(['messageId' => $message->public_id, 'personId' => $person->public_id, 'notificationKey' => 'security.passwordChanged', 'channel' => 'email', 'permanent' => true], ApiTestCase::withoutTags($bounced[0][1]));
        $this->assertSame(1, DB::table('suppressed_addresses')->whereRaw('lower(address) = lower(?)', [$email])->count());

        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));
        $this->assertSame([['email', 'bounced'], ['chatDirectMessage', 'sent']], $this->channelStates($person), 'The next send tries the next channel.');
        $this->assertCount(1, $this->outbox->to($account));
    }

    public function test_a_complaint_marks_the_message_and_lists_the_address(): void
    {
        $this->transport();
        $person = $this->people->person();
        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));
        $message = $this->messagesOf($person)[0];

        $this->report((string) $message->external_message_ref, $this->emailOf($person), DeliveryReportType::Complained, false);

        $this->assertSame([['email', 'complained']], $this->channelStates($person));
        $this->assertSame(SuppressionReason::Complained, $this->app->make(SuppressionList::class)->getReason($this->emailOf($person)));
        $this->assertSame([HookName::MessageComplained], $this->messageHooks());
    }

    public function test_a_passing_bounce_marks_the_message_and_lists_nothing(): void
    {
        $this->transport();
        $person = $this->people->person();
        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));
        $message = $this->messagesOf($person)[0];

        $this->report((string) $message->external_message_ref, $this->emailOf($person), DeliveryReportType::Bounced, false);

        $this->assertSame([['email', 'bounced']], $this->channelStates($person));
        $this->assertNull($this->app->make(SuppressionList::class)->getReason($this->emailOf($person)));
        $this->assertSame([HookName::MessageBounced], $this->messageHooks());
    }

    public function test_a_hard_bounce_that_names_another_address_lists_the_address_the_message_was_sent_to(): void
    {
        $this->transport();
        $person = $this->people->person();
        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));
        $message = $this->messagesOf($person)[0];
        $forwardedTo = 'forwarded-'.bin2hex(random_bytes(4)).'@elsewhere.example.org';

        $this->report((string) $message->external_message_ref, $forwardedTo, DeliveryReportType::Bounced, true);

        $this->assertSame(SuppressionReason::Bounced, $this->app->make(SuppressionList::class)->getReason($this->emailOf($person)), 'The address on the message\'s record is listed.');
        $this->assertNull($this->app->make(SuppressionList::class)->getReason($forwardedTo), 'The address the report names is not.');
    }

    public function test_a_report_of_a_message_unknown_here_still_lists_the_address_and_announces_nothing(): void
    {
        $address = 'unknown-'.bin2hex(random_bytes(4)).'@example.org';

        $this->report('elsewhere-'.bin2hex(random_bytes(4)), $address, DeliveryReportType::Bounced, true);

        $this->assertSame(SuppressionReason::Bounced, $this->app->make(SuppressionList::class)->getReason($address));
        $this->assertSame([], $this->messageHooks());
    }

    /**
     * The hooks about messages announced so far, in order.
     *
     * @return list<HookName>
     */
    private function messageHooks(): array
    {
        return array_values(array_filter(array_column($this->hooks->announced, 0), static fn (HookName $hook): bool => in_array($hook, [HookName::MessageBounced, HookName::MessageComplained], true)));
    }
}
