<?php

declare(strict_types=1);

namespace Tests\Feature\Reimbursements;

use App\Enums\Catalogue\HookName;
use App\Enums\Reimbursements\ReimbursementRequestState;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Files\StoredFile;
use App\Models\InstructorPay\PersonEarning;
use App\Models\People\Person;
use App\Models\Reimbursements\ReimbursementReceipt;
use App\Models\Reimbursements\ReimbursementRequest;
use App\Models\Sessions\Session;
use App\Services\InstructorPay\InstructorPayTaskList;
use App\Services\Programs\ProgramInstructors;
use App\Services\Reimbursements\PersonOfReimbursementRequest;
use App\Services\Reimbursements\ReimbursementReceipts;
use App\Services\Reimbursements\ReimbursementsTaskList;
use App\Services\Sessions\SessionInstructors;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\RecordNames;
use App\Support\Tasks\TaskDetails;
use Carbon\CarbonImmutable;
use Tests\Support\Database\CountsStatements;

/**
 * A reimbursement request: a person asks for their own with the receipt's pictures kept encrypted, reads and withdraws
 * their own alone, and the request waits on the treasurer's list Reimbursements until it ends, announced at each act
 * (PAY-74, PAY-76, PAY-78, QUE-3, PRM-15).
 */
final class ReimbursementRequestTest extends ReimbursementRequestsTestCase
{
    use CountsStatements;

    public function test_an_instructor_of_the_class_asks_with_the_receipt_and_the_request_waits(): void
    {
        [$session, $teacher] = $this->teachingClass();

        $made = $this->ask($session, $teacher)->assertStatus(201);

        $id = (string) $made->json('id');
        $made->assertJsonPath('state', 'waiting')->assertJsonPath('person.id', $teacher->public_id)->assertJsonPath('session.id', $session->public_id)->assertJsonPath('method', 'paidOut')
            ->assertJsonPath('amount.amount', 4250)->assertJsonPath('description', 'Plywood and glue for the students')->assertJsonPath('earning', null)->assertJsonPath('credit', null)->assertJsonCount(1, 'receipts');
        $request = $this->request($id);
        $receipt = $this->stored(ReimbursementReceipt::class)->where('reimbursement_request_id', $request->id)->sole();
        $file = $this->stored(StoredFile::class)->where('purpose', ReimbursementReceipts::PURPOSE)->where('owner_id', $receipt->id)->sole();
        $this->assertNotNull($file->encrypted_key, 'A receipt is kept encrypted.');
        $this->assertSame([2, 2], [$receipt->width, $receipt->height]);
        $this->assertSame(1, $this->hooksAbout(HookName::ReimbursementRequestCreated->value, 'reimbursementRequestId', $id));
        $this->assertSame('Plywood and glue for the students ('.$id.')', $this->app->make(RecordNames::class)->shown('reimbursementRequestId', $id));
    }

    public function test_a_class_canceled_or_done_with_takes_an_ask_and_one_class_takes_several_but_not_from_one_taken_off(): void
    {
        [$session, $teacher] = $this->teachingClass();
        $this->submitLast($session, $teacher);
        $this->travelTo(now()->addDays(30));
        [$canceled, $canceledTeacher] = $this->teachingClass();
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$canceled->public_id.'/cancel', ['reason' => 'The room is flooded.'], $this->sessionsAdmin())->assertStatus(200);

        $this->ask($session, $teacher)->assertStatus(201);
        $this->ask($session, $teacher)->assertStatus(201);
        $this->ask($canceled, $canceledTeacher)->assertStatus(201);
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, []));
        $this->ask($session, $teacher)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['sessionId']]]);

        $this->assertSame(2, $this->stored(ReimbursementRequest::class)->where('session_id', $session->id)->count(), 'Both asks stand after the instructor is taken off.');
    }

    public function test_an_ask_with_no_receipt_with_four_or_for_nothing_is_refused_and_nothing_is_kept(): void
    {
        [$session, $teacher] = $this->teachingClass();
        $picture = base64_encode(self::png());

        $this->ask($session, $teacher, ['receiptsBase64' => []])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->ask($session, $teacher, ['receiptsBase64' => [$picture, $picture, $picture, $picture]])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->ask($session, $teacher, ['amount' => $this->amount(0)])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->ask($session, $teacher, ['receiptsBase64' => ['not base64!']])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');

        $this->assertSame(0, $this->stored(ReimbursementRequest::class)->where('session_id', $session->id)->count());
    }

    public function test_a_receipt_that_is_no_picture_is_refused_naming_it_and_nothing_is_kept(): void
    {
        [$session, $teacher] = $this->teachingClass();

        $this->ask($session, $teacher, ['receiptsBase64' => [base64_encode(self::png()), base64_encode('%PDF-1.4 a receipt')]])
            ->assertStatus(422)->assertJsonPath('error.code', 'fileRefused')->assertJsonStructure(['error' => ['fields' => ['receiptsBase64.1']]]);

        $this->assertSame(0, $this->stored(ReimbursementRequest::class)->where('session_id', $session->id)->count());
        $this->assertSame(0, $this->stored(ReimbursementReceipt::class)->whereNotIn('reimbursement_request_id', $this->stored(ReimbursementRequest::class)->select('id'))->count());
    }

    public function test_anyone_signed_in_asks_from_billing_naming_no_class_and_a_class_must_name_them(): void
    {
        [$session] = $this->teachingClass();
        [, $otherTeacher] = $this->teachingClass();
        $member = $this->people->withSignIn();

        $this->ask(null, $member, ['method' => 'credit'])->assertStatus(201)->assertJsonPath('session', null)->assertJsonPath('method', 'credit')->assertJsonPath('person.id', $member->public_id);
        $this->ask($session, $member)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['sessionId']]]);
        $this->ask($session, $otherTeacher)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->ask(null, $member, ['sessionId' => $this->unknownId()->value])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->ask(null, $member, ['method' => 'cash'])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');

        $this->assertSame(0, $this->stored(ReimbursementRequest::class)->where('session_id', $session->id)->count());
        $this->assertSame(1, $this->stored(ReimbursementRequest::class)->where('person_id', $member->id)->count());
    }

    public function test_nobody_asks_for_another_person_not_even_the_treasurer(): void
    {
        $member = $this->people->withSignIn();
        [, $other] = $this->signedIn(person: $this->people->withSignIn());
        [, $treasurer] = $this->treasurer();

        $this->ask(null, $member, as: $other)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.reimbursementRequest.mine.create');
        $this->ask(null, $member, as: $treasurer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame(0, $this->stored(ReimbursementRequest::class)->where('person_id', $member->id)->count());
    }

    public function test_a_repeat_with_the_key_answers_the_first_and_an_ask_without_a_key_is_refused(): void
    {
        [$session, $teacher] = $this->teachingClass();
        $key = self::idempotencyKey();

        $first = (string) $this->ask($session, $teacher, key: $key)->assertStatus(201)->json('id');
        $this->ask($session, $teacher, key: $key)->assertStatus(201)->assertJsonPath('id', $first);
        $this->freshKeyForEachWrite = false;
        $this->ask($session, $teacher, key: '')->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');

        $this->assertSame(1, $this->stored(ReimbursementRequest::class)->where('session_id', $session->id)->count());
    }

    public function test_the_person_reads_and_lists_their_own_and_another_person_is_answered_as_missing(): void
    {
        [$session, $teacher] = $this->teachingClass();
        $request = $this->asked($session, $teacher);
        [, $own] = $this->signedIn(person: $teacher);
        [, $other] = $this->signedIn(person: $this->people->withSignIn());
        [, $treasurer] = $this->treasurer();

        $this->callOperation('GET', '/api/v1/reimbursementRequests/'.$request->public_id, headers: $own)->assertStatus(200)->assertJsonPath('id', $request->public_id);
        $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/reimbursementRequests?sessionId='.$session->public_id, headers: $own)->assertStatus(200)->assertJsonPath('items.0.id', $request->public_id);
        $this->callOperation('GET', '/api/v1/reimbursementRequests/'.$request->public_id, headers: $other)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/reimbursementRequests', headers: $other)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/reimbursementRequests?state=waiting&personId='.$teacher->public_id, headers: $own)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/reimbursementRequests?state=waiting&personId='.$teacher->public_id, headers: $treasurer)->assertStatus(200)->assertJsonPath('items.0.id', $request->public_id);
    }

    public function test_the_read_of_the_class_gives_the_person_their_own_requests_on_it_and_another_person_none(): void
    {
        [$session, $teacher] = $this->teachingClass();
        $request = $this->asked($session, $teacher);
        $this->asked(null, $teacher);
        [, $own] = $this->signedIn(person: $teacher);
        $other = $this->people->withSignIn();
        $this->teach($session, [$teacher, $other]);
        [, $asOther] = $this->signedIn(person: $other);

        $listed = $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/reimbursementRequests?sessionId='.$session->public_id, headers: $own)->assertStatus(200);
        $read = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $own)->assertStatus(200);

        $this->assertSame([$request->public_id], array_column((array) $read->json('yours.reimbursementRequests'), 'id'), 'Their own on this class, and not the one from Billing.');
        $this->assertSame($listed->json('items'), $read->json('yours.reimbursementRequests'), 'As their list filtered by the class answers them.');
        $this->assertSame([], $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $asOther)->assertStatus(200)->json('yours.reimbursementRequests'), 'Another instructor of the class is given none of them.');
    }

    public function test_a_receipt_is_given_to_the_person_and_a_reader_of_reimbursements_and_to_nobody_else(): void
    {
        [$session, $teacher] = $this->teachingClass();
        $request = $this->asked($session, $teacher);
        [, $own] = $this->signedIn(person: $teacher);
        $url = (string) $this->callOperation('GET', '/api/v1/reimbursementRequests/'.$request->public_id, headers: $own)->json('receipts.0.url');
        $path = (string) parse_url($url, PHP_URL_PATH);
        [, $treasurer] = $this->treasurer();
        [, $other] = $this->signedIn(person: $this->people->withSignIn());
        [, $coTeacher] = $this->signedIn(person: $this->teachToo($session, $teacher));

        foreach (['the instructor' => $own, 'a reader of instructor pay' => $treasurer] as $who => $as) {
            $read = $this->callOperation('GET', $path, headers: $as);
            $this->assertSame(200, $read->getStatusCode(), $who.': '.$read->getContent());
            $this->assertSame(self::png(), $read->streamedContent(), "{$who} is given it.");
            $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        }
        $this->callOperation('GET', $path, headers: $other)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', $path, headers: $coTeacher)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        [, $theirs] = $this->signedIn(person: $teacher);
        $another = $this->asked($session, $teacher);
        $this->callOperation('GET', '/api/v1/reimbursementRequests/'.$another->public_id.'/receipts/'.basename($path), headers: $theirs)->assertStatus(404);
    }

    public function test_the_person_withdraws_one_that_waits_twice_as_once_and_not_one_answered(): void
    {
        [$session, $teacher] = $this->teachingClass();
        $waiting = $this->asked($session, $teacher);
        $declined = $this->asked($session, $teacher);
        [, $treasurer] = $this->treasurer();
        $this->decline($declined, $treasurer)->assertStatus(200);

        $this->withdraw($waiting, $teacher)->assertStatus(200)->assertJsonPath('state', 'withdrawn');
        $this->withdraw($waiting, $teacher)->assertStatus(200)->assertJsonPath('state', 'withdrawn');
        $this->withdraw($declined, $teacher)->assertStatus(409)->assertJsonPath('error.code', 'reimbursementRequestEnded');
        $this->withdraw($this->asked($session, $teacher), $this->people->withSignIn())->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame(1, $this->hooksAbout(HookName::ReimbursementRequestWithdrawn->value, 'reimbursementRequestId', $waiting->public_id));
    }

    public function test_the_task_list_holds_a_request_that_waits_and_drops_it_on_each_end(): void
    {
        [$session, $teacher] = $this->teachingClass();
        [, $treasurer] = $this->treasurer();
        $approved = $this->asked($session, $teacher);
        $declined = $this->asked($session, $teacher);
        $withdrawn = $this->asked($session, $teacher);

        $list = $this->app->make(ReimbursementsTaskList::class);
        foreach ([$approved, $declined, $withdrawn] as $request) {
            $this->assertContains($request->public_id, $this->taskIds(), 'It waits on the list.');
            $fact = $list->find($request->publicId());
            $this->assertSame([TaskRecordType::ReimbursementRequest, $teacher->id, 4250], [$fact?->type, $fact?->person?->id, $fact?->reimbursementRequest?->amount->amount]);
        }
        $this->approve($approved, ['method' => 'credit'], $treasurer)->assertStatus(200);
        $this->decline($declined, $treasurer)->assertStatus(200);
        $this->withdraw($withdrawn, $teacher)->assertStatus(200);

        $ids = $this->taskIds();
        foreach ([$approved, $declined, $withdrawn] as $request) {
            $this->assertNotContains($request->public_id, $ids, 'It leaves when it ends.');
        }
        $owed = $this->asked(null, $teacher, 1500);
        $this->approve($owed, [], $treasurer)->assertStatus(200);
        $this->assertContains($owed->public_id, $this->taskIds(), 'Approved paid out, it stays while its line is owed.');
        $fact = $list->find($owed->publicId());
        $this->assertSame([ReimbursementRequestState::Approved, 1500, null], [$fact?->reimbursementRequest?->state, $fact?->reimbursementRequest?->amount->amount, $fact?->reimbursementRequest?->sessionId]);
        $line = $this->stored(PersonEarning::class)->whereKey($this->request($owed->public_id)->earning_id)->sole();
        $this->assertNotContains($line->public_id, array_map(static fn (TaskDetails $fact): string => $fact->recordId->value, $this->app->make(InstructorPayTaskList::class)->list()), 'Its line is not on the list of instructor pay.');
        $this->voidRequest($owed, $treasurer)->assertStatus(200);
        $this->assertNotContains($owed->public_id, $this->taskIds(), 'Voided, it leaves.');
    }

    public function test_the_treasurer_is_told_of_a_new_request_and_the_person_of_each_answer(): void
    {
        [$session, $teacher] = $this->teachingClass();
        [, $treasurer] = $this->treasurer();
        $approved = $this->asked($session, $teacher);
        $declined = $this->asked($session, $teacher);
        $this->approve($approved, ['amount' => $this->amount(4000), 'reason' => 'The tax was not for the class.'], $treasurer)->assertStatus(200);
        $this->decline($declined, $treasurer)->assertStatus(200);
        $this->voidRequest($approved, $treasurer)->assertStatus(200);

        $this->assertSame(['treasurer'], $this->notice('reimbursementRequest.created')->startingRoleKeys);
        $this->assertTrue($this->notice('reimbursementRequest.created')->canBeTurnedOff);
        foreach (['approved', 'declined', 'voided'] as $answer) {
            $this->assertFalse($this->notice('reimbursementRequest.'.$answer)->canBeTurnedOff, "The {$answer} notice is about the person's own money.");
        }
        $receivers = $this->app->make(PersonOfReimbursementRequest::class);
        $credited = $this->asked(null, $teacher, 900, 'credit');
        $this->approve($credited, [], $treasurer)->assertStatus(200);
        $approval = $receivers->getTargets($this->notice('reimbursementRequest.approved'), $this->hook(HookName::ReimbursementRequestApproved, $credited));
        $this->assertSame(['$9.00', 'Plywood and glue for the students', 'It is credit on your account, taken off your next purchase or dues.'], [$approval[0]->parameters['amount'], $approval[0]->parameters['what'], $approval[0]->parameters['way']]);
        $this->assertSame([], $receivers->getTargets($this->notice('reimbursementRequest.approved'), $this->hook(HookName::ReimbursementRequestApproved, $approved)), 'A voided approval tells nobody it was approved.');
        $voided = $receivers->getTargets($this->notice('reimbursementRequest.voided'), $this->hook(HookName::ReimbursementRequestVoided, $approved));
        $this->assertSame([$teacher->id, 'Approved twice by mistake.'], [$voided[0]->recipient->person?->id, $voided[0]->parameters['reason']]);
        $told = $receivers->getTargets($this->notice('reimbursementRequest.declined'), $this->hook(HookName::ReimbursementRequestDeclined, $declined));
        $this->assertSame([$teacher->id, 'The receipt is for a personal purchase.'], [$told[0]->recipient->person?->id, $told[0]->parameters['reason']]);
        $this->assertSame(1, $this->hooksAbout(HookName::ReimbursementRequestVoided->value, 'reimbursementRequestId', $approved->public_id));
    }

    /**
     * A second instructor of a class, who teaches it beside the first.
     *
     * @param  Session  $session  The class.
     * @param  Person  $first  Its instructor now.
     */
    private function teachToo(Session $session, Person $first): Person
    {
        $second = $this->people->withSignIn();
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $this->programOf($session), $second));
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, [$first, $second]));

        return $second;
    }

    /**
     * The ids of the records the list Reimbursements holds, as its reader gives them.
     *
     * @return list<string>
     */
    private function taskIds(): array
    {
        return array_map(static fn (TaskDetails $fact): string => $fact->recordId->value, $this->app->make(ReimbursementsTaskList::class)->list());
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

    public function test_a_page_of_four_requests_of_four_instructors_costs_the_statements_of_one(): void
    {
        [, $treasurer] = $this->treasurer();
        $asked = function (): string {
            [$session, $teacher] = $this->teachingClass();

            return $this->asked($session, $teacher)->public_id;
        };
        $first = $asked();
        // The requests are oldest first, and the page starts at the test's first, whatever requests earlier tests left.
        $path = $this->pageFrom('/api/v1/reimbursementRequests?', $first, $treasurer);
        $page = fn (int $limit): \Closure => fn (): mixed => $this->callOperation('GET', $path.'limit='.$limit, headers: $treasurer)->assertStatus(200);
        $page(1)()->assertJsonPath('items.0.id', $first);
        $one = $this->statementCount($page(1));
        foreach (range(1, 3) as $more) {
            $asked();
        }

        $page(4)()->assertJsonCount(4, 'items');
        $this->assertSame($one, $this->statementCount($page(4)), 'Four requests, each of an instructor and a class of its own with a receipt, cost what one does.');
    }
}
