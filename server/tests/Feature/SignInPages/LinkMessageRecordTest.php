<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\People\SignInAddresses;
use App\Enums\SignInPages\LinkKind;
use App\Services\SignInPages\LinkMessages;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\SignInPages\SignInPagesNotices;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Notifications\NotificationsTestCase;

/**
 * A link the sign-in pages send, through the real notifications part (docs/design.md SEC-20, SEC-32,
 * MSG-8, LOG-3): the four notices are in the catalogue with the link as their secret parameter, the
 * message the transport carries holds the link, and the message's record, the audit trail and the log
 * do not hold its secret.
 */
final class LinkMessageRecordTest extends NotificationsTestCase
{
    public function test_the_four_notices_are_declared_by_email_with_the_link_secret(): void
    {
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach ([SignInPagesNotices::SIGN_IN_LINK, SignInPagesNotices::RESET_LINK, SignInPagesNotices::FRESH_PROOF_LINK, SignInPagesNotices::SIGN_IN_ADDRESS_LINK] as $key) {
            $entry = $catalogue->find($key);
            $this->assertNotNull($entry, $key);
            $this->assertSame(['link'], $entry->secretParameters, $key);
            $this->assertFalse($entry->canBeTurnedOff, $key);
            $this->assertNull($entry->hook, $key);
        }
    }

    public function test_the_message_carries_the_link_and_no_record_audit_entry_or_log_line_holds_its_secret(): void
    {
        $this->transport();
        $person = $this->people->withSignIn();
        $address = (string) $this->app->make(SignInAddresses::class)->of($person)?->value;

        $this->asJob(function () use ($person): void {
            $this->app->make(LinkMessages::class)->sendToSignInAddress($person, LinkKind::SignIn);
        });

        $carried = $this->outbox->to($address);
        $this->assertCount(1, $carried);
        $this->assertSame(1, preg_match('#/signIn/links\?secret=([A-Za-z0-9_-]{43})#', $carried[0]->text, $found), 'The message carries the link.');
        $secret = $found[1] ?? '';
        $this->assertSame(43, strlen($secret));
        $message = $this->messagesOf($person)[0];
        $this->assertArrayNotHasKey('link', $message->parameterValues());
        foreach (['messages', 'sign_in_links', 'audit_entries', 'audit_sensitive_values'] as $table) {
            foreach (DB::table($table)->get() as $row) {
                $this->assertStringNotContainsString($secret, (string) json_encode($row), "No row of {$table} holds the secret.");
            }
        }
        $this->assertNotSame([], $this->log->entries());
        $this->assertStringNotContainsString($secret, (string) json_encode($this->log->entries()), 'No log line holds the secret.');
    }

    public function test_a_second_link_asked_for_the_same_day_is_sent_as_well(): void
    {
        $this->transport();
        $person = $this->people->withSignIn();
        $address = (string) $this->app->make(SignInAddresses::class)->of($person)?->value;
        $this->travelTo(CarbonImmutable::now('UTC')->startOfDay()->addHours(10));

        $this->asJob(function () use ($person): void {
            $this->app->make(LinkMessages::class)->sendToSignInAddress($person, LinkKind::SignIn);
        });
        $this->travel(7)->minutes();
        $this->asJob(function () use ($person): void {
            $this->app->make(LinkMessages::class)->sendToSignInAddress($person, LinkKind::SignIn);
        });

        $carried = $this->outbox->to($address);
        $this->assertCount(2, $carried, 'Each link a person asks for is sent, however alike its message is.');
        $this->assertNotSame($carried[0]->text, $carried[1]->text, 'Each carries a link of its own.');
    }
}
