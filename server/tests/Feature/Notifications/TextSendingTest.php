<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Capabilities\TextReplies;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationTextConsentEnding;
use App\Enums\Notifications\NotificationTextConsentPlace;
use App\Enums\People\SuppressionReason;
use App\Models\Notifications\TextConsent;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Notifications\TextConsentRepository;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\TextNoticeGuard;
use App\Support\Notifications\TextSettings;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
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
        $this->assertSame('Hello '.$person->display_name.'. A payment did not go through.', $text->text);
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

    public function test_the_number_consented_at_is_not_texted_once_it_is_no_longer_confirmed(): void
    {
        $this->transport(['carriesEmail', 'carriesText']);
        $entry = $this->declareTextNotice([Channel::Text, Channel::Email]);
        $person = $this->knownPerson();
        $this->consent($person, $this->phone($person));
        $this->changePhonePoint($person, static function (ContactPoint $point): void {
            $point->confirmed_at = null;
        });

        $this->sendTo($entry, $person);

        $this->assertSame([['email', $this->emailOf($person)]], $this->carried());
    }

    public function test_the_number_consented_at_is_not_texted_once_it_is_marked_not_working(): void
    {
        $this->transport(['carriesEmail', 'carriesText']);
        $entry = $this->declareTextNotice([Channel::Text, Channel::Email]);
        $person = $this->knownPerson();
        $this->consent($person, $this->phone($person));
        $this->changePhonePoint($person, static function (ContactPoint $point): void {
            $point->suppression_reason = SuppressionReason::Bounced;
        });

        $this->sendTo($entry, $person);

        $this->assertSame([['email', $this->emailOf($person)]], $this->carried());
    }

    public function test_a_new_confirmed_number_is_not_texted_under_the_consent_given_at_the_old_one(): void
    {
        $this->transport(['carriesEmail', 'carriesText']);
        $entry = $this->declareTextNotice([Channel::Text, Channel::Email]);
        $person = $this->knownPerson();
        $this->consent($person, $this->phone($person, '+1 555 010 4471'));
        $this->phone($person, '+1 555 020 9999');

        $this->sendTo($entry, $person);

        $this->assertSame([['email', $this->emailOf($person)]], $this->carried());
        $this->assertSame('+15550104471', $this->app->make(TextConsentRepository::class)->standing($person)?->phone, 'The consent stands, at the number it was given at, and is not given again by itself.');
    }

    public function test_a_number_written_without_its_country_code_is_kept_in_e164_and_a_stop_from_it_ends_its_texts(): void
    {
        $this->settings->set(TextSettings::COUNTRY_CODE, '1');
        $this->transport(['carriesEmail', 'carriesText']);
        $entry = $this->declareTextNotice([Channel::Text, Channel::Email]);
        $person = $this->knownPerson();
        $consent = $this->consent($person, $this->phone($person, '555 010 4477'));
        $this->sendTo($entry, $person);

        $stop = $this->actors->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), fn (): mixed => $this->app->make(TextReplies::class)->stop('+15550104477'));
        $this->sendTo($entry, $person);

        $this->assertSame('+15550104477', $consent->phone, 'The consent keeps the number in E.164.');
        $this->assertSame([['text', '+15550104477'], ['email', $this->emailOf($person)]], $this->carried(), 'The transport was handed the number in E.164, and after the stop the notice went by email.');
        $this->assertSame(TextSettings::DEFAULT_STOP_REPLY, $stop);
        $this->assertNull($this->app->make(TextConsentRepository::class)->standing($person));
        $this->assertFalse($this->log->has('warning', 'A reply of stop ended no consent to texts'));
    }

    public function test_a_stop_that_ends_nothing_is_still_answered_and_logged_as_a_warning(): void
    {
        $stop = $this->actors->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), fn (): mixed => $this->app->make(TextReplies::class)->stop('+15550109999'));

        $this->assertSame(TextSettings::DEFAULT_STOP_REPLY, $stop);
        $this->assertTrue($this->log->has('warning', 'A reply of stop ended no consent to texts'));
    }

    public function test_a_number_written_without_its_country_code_is_given_no_consent_while_the_settings_give_none(): void
    {
        $person = $this->knownPerson();
        $number = $this->phone($person, '555 010 4479');
        $book = $this->app->make(TextConsentRepository::class);

        $given = $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): mixed => $book->give($person, $number, $book->wordingVersion(), NotificationTextConsentPlace::Portal)));

        $this->assertInstanceOf(Refusal::class, $given);
        $this->assertSame(RefusalCode::PhoneNotConfirmed, $given->code);
    }

    public function test_a_consent_given_under_wording_since_changed_answers_no_number_until_the_person_agrees_again(): void
    {
        $this->transport(['carriesEmail', 'carriesText']);
        $entry = $this->declareTextNotice([Channel::Text, Channel::Email]);
        $person = $this->knownPerson();
        $number = $this->phone($person);
        $this->consent($person, $number);
        $book = $this->app->make(TextConsentRepository::class);

        $this->settings->set(TextSettings::CONSENT_WORDING, 'New words of the consent to texts. Reply STOP to end them.');
        $afterChange = $book->findNumber($person);
        $this->sendTo($entry, $person);
        $this->consent($person, $number);

        $this->assertNull($afterChange);
        $this->assertSame([['email', $this->emailOf($person)]], $this->carried(), 'Under the changed words nothing was texted.');
        $this->assertNotNull($book->findNumber($person), 'Agreeing to the words in force answers the number again.');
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

    public function test_a_text_left_waiting_is_marked_failed_when_a_stop_comes_before_its_retry_and_the_notice_goes_by_email(): void
    {
        $this->transport(['carriesEmail', 'carriesText']);
        $entry = $this->declareTextNotice([Channel::Text, Channel::Email]);
        $person = $this->knownPerson();
        $this->consent($person, $this->phone($person, '+1 555 010 4483'));
        $this->outbox->unavailable['+15550104483'] = 1;
        $origin = $this->ids->next()->value;
        try {
            $this->sendTo($entry, $person, $origin);
            $this->fail('The text waits to be tried again.');
        } catch (MessageNotYetSent) {
        }
        $waiting = $this->channelStates($person);

        $this->actors->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), fn (): string => $this->app->make(TextReplies::class)->stop('+15550104483'));
        $this->sendTo($entry, $person, $origin);

        $this->assertSame([['text', 'waiting']], $waiting);
        $this->assertEqualsCanonicalizing([['text', 'failed'], ['email', 'sent']], $this->channelStates($person), 'The text no longer waits, and the retry went by email.');
        $this->assertSame([['email', $this->emailOf($person)]], $this->carried());
    }

    public function test_a_text_the_company_refuses_because_the_number_opted_out_there_withdraws_the_consent_from_inside_the_send(): void
    {
        $this->transport(['carriesEmail', 'carriesText']);
        $entry = $this->declareTextNotice([Channel::Text, Channel::Email]);
        $person = $this->knownPerson();
        $consent = $this->consent($person, $this->phone($person, '+1 555 010 4479'));
        $this->outbox->optedOut = ['+15550104479'];

        $this->sendTo($entry, $person);
        $first = $this->channelStates($person);
        $this->sendTo($entry, $person);

        $ended = (new TextConsent)->newQuery()->whereKey($consent->id)->firstOrFail();
        $this->assertSame(NotificationTextConsentEnding::StopReply, $ended->ending, 'The stop taken in the send was kept.');
        $this->assertNotNull($ended->withdrawn_at);
        $this->assertNull($this->app->make(TextConsentRepository::class)->standing($person));
        $this->assertSame([['text', 'failed'], ['email', 'sent']], $first, 'The text failed and the notice went by its next channel.');
        $this->assertSame([['email', $this->emailOf($person)]], array_slice($this->carried(), 0, 1));
        $texts = array_filter($this->channelStates($person), static fn (array $state): bool => $state[0] === 'text');
        $this->assertCount(1, $texts, 'The next notice tried no text.');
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

    /**
     * Change the person's number for messages on its record, by its own audited save, as the part that
     * confirms numbers and the taker of delivery reports will.
     *
     * @param  Person  $person  The person.
     * @param  \Closure(ContactPoint): void  $change  The change.
     */
    private function changePhonePoint(Person $person, \Closure $change): void
    {
        $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static function () use ($person, $change): bool {
            $point = (new ContactPoint)->newQuery()->where('person_id', $person->id)->where('type', 'phone')->where('for_messages', true)->firstOrFail();
            $change($point);
            $point->save();

            return true;
        }));
    }
}
