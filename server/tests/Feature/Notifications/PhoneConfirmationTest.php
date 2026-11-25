<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\DoNotSend;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Enums\Integrations\DeliveryReportType;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationTextConsentPlace;
use App\Enums\WorkingTable;
use App\Models\Notifications\Message;
use App\Models\Notifications\TextConsent;
use App\Models\People\Person;
use App\Services\Notifications\ChannelChoice;
use App\Services\Notifications\PhoneConfirmations;
use App\Services\Notifications\TextConsentBook;
use App\Support\Api\RefusalResponse;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\PhoneConfirmationNotice;
use App\Support\Notifications\PhoneConfirmationSettings;
use App\Support\Notifications\PhoneConfirmationState;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\TextNoticeGuard;
use App\Support\Notifications\TextSettings;
use App\Support\People\DetailsChange;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\Support\FakeActorContext;

/**
 * Confirming a phone number by a code texted to it (docs/design.md SEC-14, MSG-9, MSG-6, NTF-7, D94): the
 * code goes to the number on record, at any hour, and nowhere else; a right answer confirms the number,
 * lifts it off the do-not-send list and uses the code up; five wrong answers end a code; each limit on
 * asking holds, and lets go as the clock moves; a number changed since has no code; the guard that keeps
 * every other notice off the text channel still stands; and a number written with no country code is read
 * with the organization's, or is no number for texts while that is not set.
 */
final class PhoneConfirmationTest extends PhoneConfirmationTestCase
{
    public function test_a_code_goes_to_the_number_on_record_at_any_hour_and_nowhere_else(): void
    {
        $zone = $this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE);
        $this->travelTo(CarbonImmutable::now($zone)->setTime(3, 0));
        [$person, $own] = $this->asker();
        $this->phone($person, '+1 555 010 6401', confirmed: false);

        $asked = $this->ask($person, $own);
        $this->runLastJob($person);

        $asked->assertStatus(202)->assertJsonPath('phone', '+15550106401')->assertJsonPath('confirmed', false);
        $this->assertTrue(CarbonImmutable::parse((string) $asked->json('codeExpiresAt'))->equalTo(CarbonImmutable::now()->addSeconds(PhoneConfirmationSettings::DEFAULT_LIFETIME_SECONDS)), 'The code works for ten minutes.');
        $this->assertSame(['phone', 'confirmed', 'codeExpiresAt'], array_keys((array) $asked->json()));
        $this->assertSame([['text', '+15550106401']], $this->carried(), 'One text, to the number on record, and nothing by email though the person has an address.');
        $text = $this->outbox->carried[0]['message']->text;
        $this->assertStringContainsString('10 minutes', $text);
        $this->assertStringContainsString('If you did not ask for it', $text);
        $messages = $this->messagesOf($person);
        $this->assertCount(1, $messages);
        $this->assertSame(PhoneConfirmationNotice::KEY, $messages[0]->notification_key);
        $this->assertSame('+15550106401', $messages[0]->address);
        $this->assertNull($this->phonePoint($person)->confirmed_at, 'Asking confirms nothing.');
    }

    public function test_a_right_code_confirms_lifts_the_number_and_is_used_up_and_consent_may_then_be_given(): void
    {
        [$person, $own] = $this->asker();
        $number = $this->phone($person, '+1 555 010 6402');
        $this->report('outside-'.bin2hex(random_bytes(4)), '+15550106402', DeliveryReportType::Bounced, true);
        $doNotSend = $this->app->make(DoNotSend::class);
        $this->assertNotNull($doNotSend->reasonFor('+15550106402'));

        $code = $this->codeTexted($person, $own);
        $confirmed = $this->answer($person, $code);
        $again = $this->answer($person, $code);

        $this->assertInstanceOf(PhoneConfirmationState::class, $confirmed);
        $this->assertTrue($confirmed->confirmed);
        $this->assertSame('+15550106402', $confirmed->phone);
        $this->assertNotNull($this->phonePoint($person)->confirmed_at);
        $this->assertNull($doNotSend->reasonFor('+15550106402'), 'A right answer takes the number off the do-not-send list.');
        $this->assertSame('confirmed', self::outcome($again), 'A second press, with the code used, is answered as done.');
        $this->assertNotNull(DB::table('phone_confirmation_codes')->where('person_id', $person->id)->value('used_at'), 'The code is used up.');
        $this->assertSame(0, (int) DB::table('phone_confirmation_codes')->where('person_id', $person->id)->value('wrong_answers'), 'The right answer took its count back.');
        $book = $this->app->make(TextConsentBook::class);
        $consent = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(static fn (): mixed => $book->give($person, $number, $book->wordingVersion(), NotificationTextConsentPlace::Portal)));
        $this->assertInstanceOf(TextConsent::class, $consent);
        $this->assertSame('+15550106402', $book->numberFor($person));
    }

    public function test_a_number_confirmed_and_not_listed_is_answered_as_done_and_nothing_is_sent(): void
    {
        [$person, $own] = $this->asker();
        $this->phone($person, '+1 555 010 6403');

        $this->ask($person, $own)->assertStatus(202)->assertJsonPath('confirmed', true)->assertJsonPath('codeExpiresAt', null);

        $this->assertSame([], $this->queuedFor($person), 'Nothing is sent.');
        $this->assertSame('confirmed', self::outcome($this->answer($person, '000000')), 'With no code standing, the answer is done, unchecked.');
    }

    public function test_five_wrong_answers_end_a_code(): void
    {
        [$person, $own] = $this->asker();
        $this->phone($person, '+1 555 010 6404', confirmed: false);
        $code = $this->codeTexted($person, $own);
        $wrong = $code === '000000' ? '111111' : '000000';

        $outcomes = [];
        for ($answer = 1; $answer <= 5; $answer++) {
            $outcomes[] = self::outcome($this->answer($person, $wrong, '198.51.100.'.$answer));
        }
        $right = $this->answer($person, $code);

        $this->assertSame(['phoneCodeWrong', 'phoneCodeWrong', 'phoneCodeWrong', 'phoneCodeWrong', 'phoneCodeRanOut'], $outcomes);
        $this->assertSame('phoneCodeRanOut', self::outcome($right), 'The right code no longer works once five wrong answers ended it.');
        $this->assertNull($this->phonePoint($person)->confirmed_at);
    }

    public function test_a_code_runs_out_with_the_clock_and_a_new_one_ends_the_one_before(): void
    {
        [$person, $own] = $this->asker();
        $this->phone($person, '+1 555 010 6405', confirmed: false);
        $first = $this->codeTexted($person, $own);
        $this->travel(PhoneConfirmationSettings::DEFAULT_LIFETIME_SECONDS + 1)->seconds();
        $this->assertSame('phoneCodeRanOut', self::outcome($this->answer($person, $first)));

        $second = $this->codeTexted($person, $own);
        $third = $this->codeTexted($person, $own);

        if ($second !== $third) {
            $this->assertSame('phoneCodeWrong', self::outcome($this->answer($person, $second)), 'A new code ends the one before.');
        }
        $this->assertSame('confirmed', self::outcome($this->answer($person, $third)));
    }

    public function test_each_limit_on_asking_holds_and_lets_go_as_the_clock_moves(): void
    {
        [$person, $own] = $this->asker();
        $this->phone($person, '+1 555 010 6406', confirmed: false);
        for ($asked = 1; $asked <= 3; $asked++) {
            $this->ask($person, $own)->assertStatus(202);
        }

        $overHour = $this->ask($person, $own);
        $overHour->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertGreaterThan(0, (int) $overHour->headers->get('Retry-After'));
        $this->assertCount(3, $this->queuedFor($person), 'An ask over the limit pushes no job.');
        $this->travel(3_601)->seconds();
        for ($asked = 4; $asked <= 6; $asked++) {
            $this->ask($person, $own)->assertStatus(202);
        }
        $this->travel(3_601)->seconds();
        $this->ask($person, $own)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->travel(86_401)->seconds();
        $this->ask($person, $own)->assertStatus(202);
    }

    public function test_one_number_cannot_be_texted_past_its_limit_through_many_records(): void
    {
        $records = [];
        for ($record = 1; $record <= 4; $record++) {
            [$person, $own] = $this->asker();
            $this->phone($person, '+1 555 010 6407', confirmed: false);
            $records[] = [$person, $own];
        }

        foreach (array_slice($records, 0, 3) as [$person, $own]) {
            $this->ask($person, $own)->assertStatus(202);
        }
        [$fourth, $asFourth] = $records[3];

        $this->ask($fourth, $asFourth)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertSame([], $this->queuedFor($fourth));
    }

    public function test_asking_from_one_address_is_limited_an_hour_whoever_asks(): void
    {
        $this->settings->set(PhoneConfirmationSettings::PER_ADDRESS_PER_HOUR, 2);
        $answers = [];
        for ($record = 1; $record <= 3; $record++) {
            [$person, $own] = $this->asker();
            $this->phone($person, sprintf('+1 555 020 %04d', 6400 + $record), confirmed: false);
            $answers[] = $this->ask($person, $own)->status();
        }

        $this->assertSame([202, 202, 429], $answers);
    }

    public function test_a_limit_counted_by_an_ask_stands_when_the_call_rolls_back(): void
    {
        $this->settings->set(PhoneConfirmationSettings::PER_PERSON_PER_HOUR, 1);
        [$person] = $this->asker();
        $this->phone($person, '+1 555 010 6408', confirmed: false);
        $confirmations = $this->app->make(PhoneConfirmations::class);

        try {
            DB::transaction(static function () use ($confirmations, $person): void {
                $confirmations->ask($person, self::ADDRESS);

                throw new \RuntimeException('The call is refused after the ask.');
            });
        } catch (\RuntimeException) {
        }
        $after = DB::transaction(static fn (): mixed => $confirmations->ask($person, self::ADDRESS));

        $this->assertInstanceOf(RefusalResponse::class, $after, 'The ask rolled back is still counted.');
        $this->assertSame(0, DB::table('phone_confirmation_codes')->where('person_id', $person->id)->count(), 'Its code rolled back with it.');
    }

    public function test_a_changed_number_has_no_code(): void
    {
        [$person, $own] = $this->asker();
        $this->phone($person, '+1 555 010 6409', confirmed: false);
        $this->ask($person, $own)->assertStatus(202);
        $this->app->make(PersonRecords::class)->changeDetails($person, new DetailsChange(changesPhone: true, phone: '+1 555 010 6410'));

        $this->runLastJob($person);
        $this->assertSame([], $this->carried(), 'A number changed before the code was made gets no text.');

        $code = $this->codeTexted($person, $own);
        $this->app->make(PersonRecords::class)->changeDetails($person, new DetailsChange(changesPhone: true, phone: '+1 555 010 6411'));

        $this->assertSame('phoneCodeRanOut', self::outcome($this->answer($person, $code)));
        $this->assertNull($this->phonePoint($person)->confirmed_at);
        $this->assertSame([['text', '+15550106410']], $this->carried(), 'The one text went to the number on record when it was asked.');
    }

    public function test_nothing_is_asked_with_no_number_a_number_that_cannot_be_texted_or_no_transport_that_carries_texts(): void
    {
        [$person, $own] = $this->asker();

        $this->ask($person, $own)->assertStatus(422)->assertJsonPath('error.code', 'noPhoneOnRecord');
        $this->phone($person, '555 010 6412', confirmed: false);
        $this->ask($person, $own)->assertStatus(422)->assertJsonPath('error.code', 'noWorkingChannel');
        $this->phone($person, '+1 555 010 6413', confirmed: false);
        $this->settings->set(TextSettings::TRANSPORT, $this->transport(['carriesEmail'])->id->value);
        $this->ask($person, $own)->assertStatus(422)->assertJsonPath('error.code', 'noWorkingChannel');

        $this->assertSame([], $this->queuedFor($person));
        $this->assertSame(0, DB::table('phone_confirmation_codes')->where('person_id', $person->id)->count());
    }

    public function test_a_number_with_no_country_code_is_no_number_for_texts_until_the_setting_is_set_and_a_stop_from_its_full_form_then_withdraws_the_consent(): void
    {
        [$person, $own] = $this->asker();
        $written = '555 010 6414';
        $this->phone($person, $written, confirmed: false);
        $this->ask($person, $own)->assertStatus(422)->assertJsonPath('error.code', 'noWorkingChannel');

        $this->settings->set(TextSettings::COUNTRY_CODE, '1');
        $asked = $this->ask($person, $own);
        $this->runLastJob($person);
        $answered = $this->answer($person, $this->lastCode());
        $consent = $this->consent($person, $written);

        $asked->assertStatus(202)->assertJsonPath('phone', '+15550106414');
        $this->assertSame([['text', '+15550106414']], $this->carried(), 'The text goes to the number in full form.');
        $this->assertSame('confirmed', self::outcome($answered));
        $this->assertSame('+15550106414', $consent->phone, 'The consent keeps the number in full form.');
        $this->assertSame(1, $this->app->make(TextConsentBook::class)->stopAt('+15550106414'), 'A stop from the full number withdraws the consent given at the short one.');
        $this->assertNull($this->app->make(TextConsentBook::class)->standing($person));
    }

    public function test_the_guard_still_keeps_every_other_notice_off_texts_and_the_code_alone_goes_at_any_hour(): void
    {
        $catalogue = $this->app->make(NotificationCatalogue::class);
        $this->assertSame([], TextNoticeGuard::problems($catalogue), 'The code is a notice that may go by text.');
        $other = $this->declareTextNotice(key: 'test.textedNotice'.ucfirst(strtr(bin2hex(random_bytes(6)), '0123456789', 'ghijklmnop')));
        $this->assertCount(1, TextNoticeGuard::problems($catalogue), 'Any other notice that names texts is still refused.');

        $zone = $this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE);
        $this->travelTo(CarbonImmutable::now($zone)->setTime(23, 30));
        [$person] = $this->asker();
        $this->phone($person, '+1 555 010 6415');
        $this->consent($person, '+1 555 010 6415');
        $choice = $this->app->make(ChannelChoice::class);
        $code = $catalogue->find(PhoneConfirmationNotice::KEY);
        $this->assertNotNull($code);
        $payment = $this->declareTextNotice();

        $this->assertFalse($choice->works($other, Channel::Text, Recipient::person($person)), 'A notice D94 does not name is never texted.');
        $this->assertFalse($choice->works($payment, Channel::Text, Recipient::person($person)), 'A D94 notice keeps to decent hours.');
        $this->assertTrue($choice->works($code, Channel::Text, Recipient::personAtNumber($person, '+15550106415')), 'The code its owner asked for goes at any hour.');
        $this->assertFalse($choice->works($code, Channel::Email, Recipient::personAtNumber($person, '+15550106415')), 'The code goes by no channel but text.');
        $this->assertFalse($code->canBeTurnedOff);
        $this->assertSame([Channel::Text], $code->channels);
    }

    public function test_the_operation_answers_another_persons_id_as_nobody_and_refuses_an_undeclared_field(): void
    {
        $subject = $this->people->person();
        $this->phone($subject, '+1 555 010 6416', confirmed: false);
        [, $asStranger] = $this->asker();
        [$admin, $asAdmin] = $this->asker();
        $this->permissions->reach($admin->publicId(), $subject->public_id);

        $missing = $this->callOperation('POST', "/api/v1/people/{$this->unknownId()->value}/phoneConfirmations", null, $asStranger)->assertStatus(403);
        $notTheirs = $this->ask($subject, $asStranger)->assertStatus(403);
        $field = $this->ask($subject, $asAdmin, ['phone' => '+1 555 010 0000']);

        $this->assertSame($missing->json('error'), $notTheirs->json('error'), 'Another person\'s number is answered as no person.');
        $this->assertSame([], $this->queuedFor($subject), 'Nothing the stranger sent asked for a code.');
        $field->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['phone']]]);
        $this->ask($subject, $asAdmin)->assertStatus(202);
        $this->assertCount(1, $this->queuedFor($subject));
    }

    public function test_a_repeat_with_the_same_idempotency_key_sends_nothing_more(): void
    {
        [$person, $own] = $this->asker();
        $this->phone($person, '+1 555 010 6417', confirmed: false);
        $key = ['Idempotency-Key' => 'phoneAsk'.bin2hex(random_bytes(8))];

        $first = $this->ask($person, [...$own, ...$key]);
        $repeat = $this->ask($person, [...$own, ...$key]);

        $first->assertStatus(202);
        $repeat->assertStatus(202);
        $this->assertSame($first->json(), $repeat->json());
        $this->assertCount(1, $this->queuedFor($person));
    }

    public function test_the_codes_are_working_state_and_a_merge_removes_the_merged_persons(): void
    {
        $this->assertNotContains('phone_confirmation_codes', AuditedModelCensus::recordTables());
        $this->assertSame('phone_confirmation_codes', WorkingTable::PhoneConfirmationCodes->value);
        [$merged, $asMerged] = $this->asker();
        [$kept, $asKept] = $this->asker();
        $this->phone($merged, '+1 555 010 6418', confirmed: false);
        $this->phone($kept, '+1 555 010 6419', confirmed: false);
        $this->ask($merged, $asMerged)->assertStatus(202);
        $this->ask($kept, $asKept)->assertStatus(202);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame(0, DB::table('phone_confirmation_codes')->where('person_id', $merged->id)->count());
        $this->assertSame(1, DB::table('phone_confirmation_codes')->where('person_id', $kept->id)->count());
    }

    public function test_the_message_record_keeps_no_code_and_the_row_keeps_only_fingerprints(): void
    {
        [$person, $own] = $this->asker();
        $this->phone($person, '+1 555 010 6420', confirmed: false);

        $code = $this->codeTexted($person, $own);

        $message = (new Message)->newQuery()->where('person_id', $person->id)->firstOrFail();
        $this->assertSame(['organization', 'minutes'], array_keys((array) json_decode($message->parameters, true, 512, JSON_THROW_ON_ERROR)));
        $row = (array) DB::table('phone_confirmation_codes')->where('person_id', $person->id)->first();
        foreach ($row as $column => $value) {
            $this->assertStringNotContainsString($code, (string) $value, "The column {$column} holds no code.");
            $this->assertStringNotContainsString('5550106420', (string) $value, "The column {$column} holds no number.");
        }
    }
}
