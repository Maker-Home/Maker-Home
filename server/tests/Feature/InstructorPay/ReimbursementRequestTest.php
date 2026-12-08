<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Events\Event;
use App\Models\Files\StoredFile;
use App\Models\InstructorPay\ReimbursementReceipt;
use App\Models\InstructorPay\ReimbursementRequest;
use App\Models\People\Person;
use App\Services\Courses\CourseInstructors;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventRules;
use App\Services\InstructorPay\InstructorPayTaskList;
use App\Services\InstructorPay\PersonOfReimbursementRequest;
use App\Services\InstructorPay\ReimbursementReceipts;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\RecordNames;
use App\Support\Tasks\TaskFact;
use Carbon\CarbonImmutable;

/**
 * An instructor's reimbursement request (docs/design.md INS-9, INS-10, INS-12, QUE-3, PRM-15): an instructor of
 * the class asks with the amount, what it was for and one to three pictures of the receipt, kept encrypted, in
 * one call; anyone who does not teach the class is refused by the permission; the instructor reads and lists
 * their own and nobody else's, the receipt included; withdraws one that waits; and a request waits on the
 * treasurer's task list until it ends, announced at each act, the instructor told of each answer.
 */
final class ReimbursementRequestTest extends ReimbursementRequestsTestCase
{
    public function test_an_instructor_of_the_class_asks_with_the_receipt_and_the_request_waits(): void
    {
        [$event, $teacher] = $this->teachingClass();

        $made = $this->ask($event, $teacher)->assertStatus(201);

        $id = (string) $made->json('id');
        $made->assertJsonPath('state', 'waiting')->assertJsonPath('instructor.id', $teacher->public_id)->assertJsonPath('event.id', $event->public_id)
            ->assertJsonPath('amount.amount', 4250)->assertJsonPath('description', 'Plywood and glue for the students')->assertJsonPath('earning', null)->assertJsonCount(1, 'receipts');
        $request = $this->request($id);
        $receipt = $this->stored(ReimbursementReceipt::class)->where('reimbursement_request_id', $request->id)->sole();
        $file = $this->stored(StoredFile::class)->where('purpose', ReimbursementReceipts::PURPOSE)->where('owner_id', $receipt->id)->sole();
        $this->assertNotNull($file->encrypted_key, 'A receipt is kept encrypted.');
        $this->assertSame([2, 2], [$receipt->width, $receipt->height]);
        $this->assertSame(1, $this->hooksAbout(HookName::ReimbursementRequestCreated->value, 'reimbursementRequestId', $id));
        $this->assertSame($this->classTitle($event).' ('.$id.')', $this->app->make(RecordNames::class)->shown('reimbursementRequestId', $id));
    }

    public function test_a_class_canceled_or_done_with_takes_an_ask_and_one_class_takes_several_but_not_from_one_taken_off(): void
    {
        [$event, $teacher] = $this->teachingClass();
        $this->submitLast($event, $teacher);
        $this->travelTo(now()->addDays(30));
        [$canceled, $canceledTeacher] = $this->teachingClass();
        $this->callOperationFromRead('POST', '/api/v1/events/'.$canceled->public_id.'/cancel', ['reason' => 'The room is flooded.'], $this->eventsAdmin())->assertStatus(200);

        $this->ask($event, $teacher)->assertStatus(201);
        $this->ask($event, $teacher)->assertStatus(201);
        $this->ask($canceled, $canceledTeacher)->assertStatus(201);
        $this->assertTrue($this->app->make(EventInstructors::class)->set($event, []));
        $this->ask($event, $teacher)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame(2, $this->stored(ReimbursementRequest::class)->where('event_id', $event->id)->count(), 'Both asks stand after the instructor is taken off.');
    }

    public function test_an_ask_with_no_receipt_with_four_or_for_nothing_is_refused_and_nothing_is_kept(): void
    {
        [$event, $teacher] = $this->teachingClass();
        $picture = base64_encode(self::png());

        $this->ask($event, $teacher, ['receiptsBase64' => []])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->ask($event, $teacher, ['receiptsBase64' => [$picture, $picture, $picture, $picture]])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->ask($event, $teacher, ['amount' => $this->amount(0)])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->ask($event, $teacher, ['receiptsBase64' => ['not base64!']])->assertStatus(400)->assertJsonPath('error.code', 'malformed');

        $this->assertSame(0, $this->stored(ReimbursementRequest::class)->where('event_id', $event->id)->count());
    }

    public function test_a_receipt_that_is_no_picture_is_refused_naming_it_and_nothing_is_kept(): void
    {
        [$event, $teacher] = $this->teachingClass();

        $this->ask($event, $teacher, ['receiptsBase64' => [base64_encode(self::png()), base64_encode('%PDF-1.4 a receipt')]])
            ->assertStatus(422)->assertJsonPath('error.code', 'fileRefused')->assertJsonStructure(['error' => ['fields' => ['receiptsBase64.1']]]);

        $this->assertSame(0, $this->stored(ReimbursementRequest::class)->where('event_id', $event->id)->count());
        $this->assertSame(0, $this->stored(ReimbursementReceipt::class)->whereNotIn('reimbursement_request_id', $this->stored(ReimbursementRequest::class)->select('id'))->count());
    }

    public function test_a_person_who_does_not_teach_the_class_is_refused_and_an_instructor_of_another_class_too(): void
    {
        [$event] = $this->teachingClass();
        [, $otherTeacher] = $this->teachingClass();

        $this->ask($event, $this->people->withSignIn())->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.reimbursementRequest.mine.create');
        $this->ask($event, $otherTeacher)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        [, $treasurer] = $this->treasurer();
        $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/reimbursementRequests', ['amount' => $this->amount(100), 'description' => 'Glue', 'receiptsBase64' => [base64_encode(self::png())]], [...$treasurer, 'Idempotency-Key' => $this->unknownId()->value])
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame(0, $this->stored(ReimbursementRequest::class)->where('event_id', $event->id)->count());
    }

    public function test_an_instructor_without_a_second_factor_live_is_asked_for_it(): void
    {
        [$event, $teacher] = $this->teachingClass();
        $as = $this->callers->signedIn($teacher, secondFactor: false)['headers'];

        $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/reimbursementRequests', ['amount' => $this->amount(100), 'description' => 'Glue', 'receiptsBase64' => [base64_encode(self::png())]], [...$as, 'Idempotency-Key' => $this->unknownId()->value])
            ->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
    }

    public function test_a_repeat_with_the_key_answers_the_first_and_an_ask_without_a_key_is_refused(): void
    {
        [$event, $teacher] = $this->teachingClass();
        $key = $this->unknownId()->value;

        $first = (string) $this->ask($event, $teacher, key: $key)->assertStatus(201)->json('id');
        $this->ask($event, $teacher, key: $key)->assertStatus(201)->assertJsonPath('id', $first);
        $this->freshKeyForEachWrite = false;
        $this->ask($event, $teacher, key: '')->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');

        $this->assertSame(1, $this->stored(ReimbursementRequest::class)->where('event_id', $event->id)->count());
    }

    public function test_the_instructor_reads_and_lists_their_own_and_another_person_is_answered_as_missing(): void
    {
        [$event, $teacher] = $this->teachingClass();
        $request = $this->asked($event, $teacher);
        [, $own] = $this->signedIn(person: $teacher);
        [, $other] = $this->signedIn(person: $this->people->withSignIn());
        [, $treasurer] = $this->treasurer();

        $this->callOperation('GET', '/api/v1/reimbursementRequests/'.$request->public_id, headers: $own)->assertStatus(200)->assertJsonPath('id', $request->public_id);
        $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/reimbursementRequests?eventId='.$event->public_id, headers: $own)->assertStatus(200)->assertJsonPath('items.0.id', $request->public_id);
        $this->callOperation('GET', '/api/v1/reimbursementRequests/'.$request->public_id, headers: $other)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/reimbursementRequests', headers: $other)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/reimbursementRequests?state=waiting&personId='.$teacher->public_id, headers: $own)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/reimbursementRequests?state=waiting&personId='.$teacher->public_id, headers: $treasurer)->assertStatus(200)->assertJsonPath('items.0.id', $request->public_id);
    }

    public function test_a_receipt_is_given_to_the_instructor_and_a_reader_of_instructor_pay_and_to_nobody_else(): void
    {
        [$event, $teacher] = $this->teachingClass();
        $request = $this->asked($event, $teacher);
        [, $own] = $this->signedIn(person: $teacher);
        $url = (string) $this->callOperation('GET', '/api/v1/reimbursementRequests/'.$request->public_id, headers: $own)->json('receipts.0.url');
        $path = (string) parse_url($url, PHP_URL_PATH);
        [, $treasurer] = $this->treasurer();
        [, $other] = $this->signedIn(person: $this->people->withSignIn());
        [, $coTeacher] = $this->signedIn(person: $this->teachToo($event, $teacher));

        foreach (['the instructor' => $own, 'a reader of instructor pay' => $treasurer] as $who => $as) {
            $read = $this->callOperation('GET', $path, headers: $as);
            $this->assertSame(200, $read->getStatusCode(), $who.': '.$read->getContent());
            $this->assertSame(self::png(), $read->streamedContent(), "{$who} is given it.");
            $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        }
        $this->callOperation('GET', $path, headers: $other)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', $path, headers: $coTeacher)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        [, $theirs] = $this->signedIn(person: $teacher);
        $another = $this->asked($event, $teacher);
        $this->callOperation('GET', '/api/v1/reimbursementRequests/'.$another->public_id.'/receipts/'.basename($path), headers: $theirs)->assertStatus(404);
    }

    public function test_the_instructor_withdraws_one_that_waits_twice_as_once_and_not_one_answered(): void
    {
        [$event, $teacher] = $this->teachingClass();
        $waiting = $this->asked($event, $teacher);
        $declined = $this->asked($event, $teacher);
        [, $treasurer] = $this->treasurer();
        $this->decline($declined, $treasurer)->assertStatus(200);

        $this->withdraw($waiting, $teacher)->assertStatus(200)->assertJsonPath('state', 'withdrawn');
        $this->withdraw($waiting, $teacher)->assertStatus(200)->assertJsonPath('state', 'withdrawn');
        $this->withdraw($declined, $teacher)->assertStatus(409)->assertJsonPath('error.code', 'reimbursementRequestEnded');
        $this->withdraw($this->asked($event, $teacher), $this->people->withSignIn())->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame(1, $this->hooksAbout(HookName::ReimbursementRequestWithdrawn->value, 'reimbursementRequestId', $waiting->public_id));
    }

    public function test_the_task_list_holds_a_request_that_waits_and_drops_it_on_each_end(): void
    {
        [$event, $teacher] = $this->teachingClass();
        [, $treasurer] = $this->treasurer();
        $approved = $this->asked($event, $teacher);
        $declined = $this->asked($event, $teacher);
        $withdrawn = $this->asked($event, $teacher);

        $list = $this->app->make(InstructorPayTaskList::class);
        foreach ([$approved, $declined, $withdrawn] as $request) {
            $this->assertContains($request->public_id, $this->taskIds(), 'It waits on the list.');
            $fact = $list->find($request->publicId());
            $this->assertSame([TaskRecordType::ReimbursementRequest, $teacher->id, 4250], [$fact?->type, $fact?->person?->id, $fact?->reimbursementRequest?->amount->amount]);
        }
        $this->approve($approved, [], $treasurer)->assertStatus(200);
        $this->decline($declined, $treasurer)->assertStatus(200);
        $this->withdraw($withdrawn, $teacher)->assertStatus(200);

        $ids = $this->taskIds();
        foreach ([$approved, $declined, $withdrawn] as $request) {
            $this->assertNotContains($request->public_id, $ids, 'It leaves when it ends.');
        }
    }

    public function test_the_treasurer_is_told_of_a_new_request_and_the_instructor_of_each_answer(): void
    {
        [$event, $teacher] = $this->teachingClass();
        [, $treasurer] = $this->treasurer();
        $approved = $this->asked($event, $teacher);
        $declined = $this->asked($event, $teacher);
        $this->approve($approved, ['amount' => $this->amount(4000), 'reason' => 'The tax was not for the class.'], $treasurer)->assertStatus(200);
        $this->decline($declined, $treasurer)->assertStatus(200);
        $this->voidRequest($approved, $treasurer)->assertStatus(200);

        $this->assertSame(['treasurer'], $this->notice('reimbursementRequest.created')->startingRoleKeys);
        $this->assertTrue($this->notice('reimbursementRequest.created')->canBeTurnedOff);
        foreach (['approved', 'declined', 'voided'] as $answer) {
            $this->assertFalse($this->notice('reimbursementRequest.'.$answer)->canBeTurnedOff, "The {$answer} notice is about the person's own money.");
        }
        $receivers = $this->app->make(PersonOfReimbursementRequest::class);
        $this->assertSame([], $receivers->targets($this->notice('reimbursementRequest.approved'), $this->hook(HookName::ReimbursementRequestApproved, $approved)), 'A voided approval tells nobody it was approved.');
        $voided = $receivers->targets($this->notice('reimbursementRequest.voided'), $this->hook(HookName::ReimbursementRequestVoided, $approved));
        $this->assertSame([$teacher->id, 'Approved against the wrong class.'], [$voided[0]->recipient->person?->id, $voided[0]->parameters['reason']]);
        $told = $receivers->targets($this->notice('reimbursementRequest.declined'), $this->hook(HookName::ReimbursementRequestDeclined, $declined));
        $this->assertSame([$teacher->id, 'The receipt is for a personal purchase.'], [$told[0]->recipient->person?->id, $told[0]->parameters['reason']]);
        $this->assertSame(1, $this->hooksAbout(HookName::ReimbursementRequestVoided->value, 'reimbursementRequestId', $approved->public_id));
    }

    /**
     * A second instructor of a class, who teaches it beside the first.
     *
     * @param  Event  $event  The class.
     * @param  Person  $first  Its instructor now.
     */
    private function teachToo(Event $event, Person $first): Person
    {
        $second = $this->people->withSignIn();
        $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $this->courseOf($event), $second));
        $this->assertTrue($this->app->make(EventInstructors::class)->set($event, [$first, $second]));

        return $second;
    }

    /**
     * The title a class is shown by.
     *
     * @param  Event  $event  The class.
     */
    private function classTitle(Event $event): string
    {
        return $this->app->make(EventRules::class)->of([$event])[$event->id]->title;
    }

    /**
     * The ids of the records the instructor pay task list holds, as its reader gives them.
     *
     * @return list<string>
     */
    private function taskIds(): array
    {
        return array_map(static fn (TaskFact $fact): string => $fact->recordId->value, $this->app->make(InstructorPayTaskList::class)->items());
    }

    /**
     * A notice of the catalogue by its key.
     *
     * @param  string  $key  Its key.
     */
    private function notice(string $key): NotificationEntry
    {
        $entry = $this->app->make(NotificationCatalogue::class)->find($key);
        $this->assertInstanceOf(NotificationEntry::class, $entry);

        return $entry;
    }

    /**
     * A hook about a request as the notifications part is given it.
     *
     * @param  HookName  $name  The hook.
     * @param  ReimbursementRequest  $request  The request.
     */
    private function hook(HookName $name, ReimbursementRequest $request): HookAnnouncement
    {
        return new HookAnnouncement($this->unknownId(), $name, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['reimbursementRequestId' => $request->public_id], [], [], null, null, null);
    }
}
