<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Capabilities\TextReplies;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationTextConsentEnding;
use App\Models\Notifications\TextConsent;
use App\Services\Notifications\TextConsentBook;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\TextNoticeGuard;
use App\Support\Notifications\TextSettings;
use Carbon\CarbonImmutable;
use Tests\Support\FakeActorContext;

/**
 * Sending a notice by text (docs/design.md MSG-9, NTF-2, NTF-7, D94): a text goes only for the notices D94
 * names, only to a number its owner confirmed and consented at, only in the decent hours, and carries the
 * short version; a reply that says stop withdraws the consent before the next message, and one that asks
 * for help is answered.
 */
final class TextSendingTest extends NotificationChoicesTestCase
{
    public function test_a_text_goes_to_the_confirmed_number_consented_at_with_the_short_version(): void
    {
        $this->transport(['carriesEmail', 'carriesText']);
        $entry = $this->declareTextNotice([Channel::Text, Channel::Email]);
        $person = $this->knownPerson();
        $this->consent($person, $this->phone($person, '+1 (555) 010-4477'));

        $this->sendTo($entry, $person);

        $this->assertSame([['text', '+15550104477']], $this->carried());
        $text = $this->outbox->carried[0]['message'];
        $this->assertNull($text->subject, 'A text carries the short version, which has no subject.');
        $this->assertSame('Hello '.$person->name.'. A payment did not go through.', $text->text);
        $this->assertSame([['text', 'sent']], $this->channelStates($person));
    }

    public function test_a_text_is_never_sent_without_consent_and_the_notice_goes_on_its_next_channel(): void
    {
        $this->transport(['carriesEmail', 'carriesText']);
        $entry = $this->declareTextNotice([Channel::Text, Channel::Email]);
        $person = $this->knownPerson();
        $this->phone($person);

        $this->sendTo($entry, $person);

        $this->assertSame([['email', $this->emailOf($person)]], $this->carried());
    }

    public function test_a_number_that_is_not_confirmed_or_was_changed_since_the_consent_is_not_texted(): void
    {
        $this->transport(['carriesEmail', 'carriesText']);
        $entry = $this->declareTextNotice([Channel::Text, Channel::Email]);
        $person = $this->knownPerson();
        $this->consent($person, $this->phone($person));
        $this->phone($person, '+1 555 020 9999', confirmed: false);

        $this->sendTo($entry, $person);

        $this->assertSame([['email', $this->emailOf($person)]], $this->carried());
        $this->assertNotNull($this->app->make(TextConsentBook::class)->standing($person), 'The consent stands, at the number it was given at, and is not given again by itself.');
    }

    public function test_a_reply_of_stop_withdraws_the_consent_before_the_next_message_and_help_is_answered(): void
    {
        $this->transport(['carriesEmail', 'carriesText']);
        $entry = $this->declareTextNotice([Channel::Text, Channel::Email]);
        $person = $this->knownPerson();
        $consent = $this->consent($person, $this->phone($person, '+1 555 010 4478'));
        $this->sendTo($entry, $person);
        $replies = $this->app->make(TextReplies::class);

        $help = $this->actors->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), static fn (): mixed => $replies->help('+15550104478'));
        $stop = $this->actors->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), static fn (): mixed => $replies->stop('+15550104478'));
        $again = $this->actors->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), static fn (): mixed => $replies->stop('+15550104478'));
        $this->sendTo($entry, $person);

        $this->assertSame(TextSettings::DEFAULT_HELP_REPLY, $help);
        $this->assertSame(TextSettings::DEFAULT_STOP_REPLY, $stop);
        $this->assertSame(TextSettings::DEFAULT_STOP_REPLY, $again, 'A second stop changes nothing more and is answered the same.');
        $this->assertSame([['text', '+15550104478'], ['email', $this->emailOf($person)]], $this->carried());
        $ended = (new TextConsent)->newQuery()->whereKey($consent->id)->firstOrFail();
        $this->assertSame(NotificationTextConsentEnding::StopReply, $ended->ending);
        $this->assertNotNull($ended->withdrawn_at);
    }

    public function test_no_text_is_sent_outside_the_decent_hours(): void
    {
        $this->transport(['carriesEmail', 'carriesText']);
        $entry = $this->declareTextNotice([Channel::Text, Channel::Email]);
        $person = $this->knownPerson();
        $this->consent($person, $this->phone($person));
        $this->travelTo(CarbonImmutable::now('UTC')->setTime(TextSettings::DEFAULT_DECENT_UNTIL, 30));

        $this->sendTo($entry, $person);

        $this->assertSame([['email', $this->emailOf($person)]], $this->carried());
    }

    public function test_a_notification_that_is_not_one_of_the_three_cannot_declare_the_text_channel_and_is_never_texted(): void
    {
        $this->transport(['carriesEmail', 'carriesText']);
        $catalogue = $this->app->make(NotificationCatalogue::class);
        $this->assertSame([], TextNoticeGuard::problems($catalogue), 'Nothing declared by any part names text outside D94.');
        $rogue = $this->declareTextNotice([Channel::Text, Channel::Email], key: 'test.textedAnyway');
        $person = $this->knownPerson();
        $this->consent($person, $this->phone($person));

        $this->sendTo($rogue, $person);

        $this->assertSame(['The notification test.textedAnyway names the text channel, which only the notices D94 names may use.'], TextNoticeGuard::problems($catalogue));
        $this->assertSame([['email', $this->emailOf($person)]], $this->carried());
    }
}
