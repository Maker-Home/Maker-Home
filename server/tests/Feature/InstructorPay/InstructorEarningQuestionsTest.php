<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Console\Commands\Test\FrontendCredentials;
use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningApproval;
use App\Models\InstructorPay\InstructorEarningQuestion;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\InstructorPay\InstructorEarningAnswers;
use App\Services\InstructorPay\InstructorEarningReferenceHolder;
use App\Services\InstructorPay\InstructorPayQueue;
use App\Services\InstructorPay\PayArrangementTables;
use App\Support\Audit\AuditPathViolation;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\People\PersonMerge;
use App\Support\Queues\QueueFact;
use Database\Fixtures\FrontendFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An instructor's question on a line of what they earned, and the treasurer's answer (docs/design.md
 * INS-7, INS-5, API-22, P7, MEM-14, QUE-3): only the line's own instructor asks, once while it waits for an
 * answer and again after; the treasurer answers it, and so does a key given the permission, named as the
 * key, which is shown only to a reader who may see integration keys. The line is in the queue while its
 * question waits, whatever its status, one item for it, and leaves once it is answered and nothing else
 * holds it. The list of lines gives the latest question, and the lines questioned, the latest first. A
 * question is never changed but by its one answer, nor removed; a merge moves its people. While the
 * migration is pending, nothing is questioned. Pay is told, so the clock is stopped and each protection
 * has its test.
 */
final class InstructorEarningQuestionsTest extends InstructorEarningQuestionsTestCase
{
    public function test_the_lines_instructor_asks_once_while_it_waits_and_another_person_is_refused(): void
    {
        $teacher = $this->people->withSignIn();
        $other = $this->people->withSignIn();
        [, $line] = $this->taughtLine($teacher, approved: false);
        [, $theirs] = $this->taughtLine($other, approved: false);
        $as = $this->asInstructor($teacher);

        $asked = $this->ask($line, $as)->assertStatus(200)->assertJsonPath('id', $line->public_id)
            ->assertJsonPath('question.note', self::NOTE)->assertJsonPath('question.answer', null)->assertJsonPath('question.answeredAt', null)->assertJsonPath('question.answeredBy', null);
        $this->assertStringContainsString('no-store', (string) $asked->headers->get('Cache-Control'));
        $this->assertSame(now()->toImmutable()->format(DATE_RFC3339), (new \DateTimeImmutable((string) $asked->json('question.askedAt')))->format(DATE_RFC3339));
        $this->ask($line, $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadyQuestioned')
            ->assertJsonPath('error.message', 'You already asked about this line. You can ask again once the treasurer answers.');
        // Another person's line is answered exactly as a line that does not exist, to its instructor's peer and
        // to the treasurer alike: only its own instructor questions it.
        $unknown = $this->callOperationFromRead('PUT', '/api/v1/instructorEarnings/'.$this->unknownId()->value.'/question', ['note' => self::NOTE], $as)->assertStatus(404)->json();
        $this->assertSame($unknown, $this->ask($theirs, $as)->assertStatus(404)->json());
        [, $treasurer] = $this->treasurer();
        $this->assertSame($unknown, $this->ask($theirs, $treasurer)->assertStatus(404)->json());
        $this->ask($line, $as, '')->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->ask($line, $as, str_repeat('a', 2001))->assertStatus(400)->assertJsonPath('error.code', 'malformed');

        $this->assertSame(1, $this->stored(InstructorEarningQuestion::class)->where('instructor_earning_id', $line->id)->count(), 'Asked once.');
        $this->assertSame(0, $this->stored(InstructorEarningQuestion::class)->where('instructor_earning_id', $theirs->id)->count(), 'Another person\'s line is not questioned.');
        $question = $this->stored(InstructorEarningQuestion::class)->where('instructor_earning_id', $line->id)->sole();
        $this->assertSame($teacher->id, $question->asked_by_person_id);
        [, $token] = $this->signedInWithPersonalToken(person: $teacher);
        [, $second] = $this->taughtLine($teacher, approved: false);
        $this->ask($second, $token)->assertStatus(200)->assertJsonPath('question.note', self::NOTE);
    }

    public function test_the_treasurer_answers_once_and_the_line_may_be_questioned_again(): void
    {
        $teacher = $this->people->withSignIn();
        [, $line] = $this->taughtLine($teacher);
        $as = $this->asInstructor($teacher);
        [$treasurer, $treasurerAs] = $this->treasurer();
        $this->answer($line, $treasurerAs)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->ask($line, $as)->assertStatus(200);
        $this->answer($line, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $answered = $this->answer($line, $treasurerAs)->assertStatus(200)->assertJsonPath('question.answer', self::ANSWER)->assertJsonPath('question.answeredBy.id', $treasurer->public_id);
        $this->assertSame(now()->toImmutable()->format(DATE_RFC3339), (new \DateTimeImmutable((string) $answered->json('question.answeredAt')))->format(DATE_RFC3339));
        $this->answer($line, $treasurerAs)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/instructorEarnings', headers: $as)->assertStatus(200)
            ->assertJsonPath('items.0.question.answer', self::ANSWER);
        $this->ask($line, $as, 'One more thing about the materials.')->assertStatus(200)->assertJsonPath('question.note', 'One more thing about the materials.')->assertJsonPath('question.answer', null);

        $questions = array_values($this->stored(InstructorEarningQuestion::class)->where('instructor_earning_id', $line->id)->orderBy('id')->get()->all());
        $this->assertCount(2, $questions);
        $this->assertSame([$treasurer->id, null], [$questions[0]->answered_by_person_id, $questions[0]->answered_by_integration_key_id]);
        $this->assertNull($questions[1]->answered_at);
    }

    public function test_a_key_given_the_permission_answers_named_as_the_key_and_one_without_is_refused(): void
    {
        $teacher = $this->people->withSignIn();
        [, $line] = $this->taughtLine($teacher);
        $this->ask($line, $this->asInstructor($teacher))->assertStatus(200);
        $made = KeysAlone::make($this->app, $this->people, [Permission::MoneyInstructorPayManage, Permission::MembersPersonView]);
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MoneyInstructorPayView, Permission::MembersPersonView]);

        $this->answer($line, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->answer($line, KeysAlone::headers($made))->assertStatus(200)->assertJsonPath('question.answer', self::ANSWER)->assertJsonPath('question.answeredBy', null);
        $this->answer($line, KeysAlone::headers($made))->assertStatus(404);

        $question = $this->stored(InstructorEarningQuestion::class)->where('instructor_earning_id', $line->id)->sole();
        $this->assertSame([null, $made->key->id], [$question->answered_by_person_id, $question->answered_by_integration_key_id]);
        $this->assertActorIsTheKey($question->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'instructor_earning_questions', $question->id, 'answered', $teacher->id);
        [, $seeing] = $this->signedIn([Permission::MoneyInstructorPayView, Permission::MembersPersonView, Permission::SystemIntegrationKeyView]);
        [, $unseeing] = $this->signedIn([Permission::MoneyInstructorPayView, Permission::MembersPersonView]);
        $this->assertSame($made->key->public_id, $this->listedQuestionOf($line, $seeing)['answeredByIntegrationKeyId']);
        $this->assertArrayNotHasKey('answeredByIntegrationKeyId', $this->listedQuestionOf($line, $unseeing));
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_answer_as_the_person(): void
    {
        $teacher = $this->people->withSignIn();
        [, $first] = $this->taughtLine($teacher);
        [, $second] = $this->taughtLine($teacher);
        $as = $this->asInstructor($teacher);
        $this->ask($first, $as)->assertStatus(200);
        $this->ask($second, $as)->assertStatus(200);
        [$owner] = $this->treasurer();
        [, $token] = $this->signedInWithPersonalToken(person: $owner);
        $given = FrontendCredentials::fresh();
        $this->app->make(FrontendFixture::class)->registered($given->clientId, $given->clientSecret, $given->frontendKey, 'https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return');
        [$beside, $besideAs] = $this->treasurer();

        $this->answer($first, $token)->assertStatus(200);
        $this->answer($second, [...$besideAs, 'MH-Integration-Key' => $given->frontendKey])->assertStatus(200);

        $this->assertSame([$owner->id, null], $this->answerers($first), 'A personal token answers as its person.');
        $this->assertSame([$beside->id, null], $this->answerers($second));
    }

    public function test_the_queue_holds_a_questioned_line_of_each_status_once_and_drops_it_when_answered(): void
    {
        $teacher = $this->people->withSignIn();
        [, $waiting] = $this->taughtLine($teacher, 1000, approved: false);
        [, $approved] = $this->taughtLine($teacher, 2000);
        [, $paid] = $this->taughtLine($teacher, 3000);
        [, $treasurerAs] = $this->treasurer();
        $this->record($teacher, [$paid], $treasurerAs)->assertStatus(201);
        $queue = $this->app->make(InstructorPayQueue::class);
        $this->assertNull($queue->find($paid->publicId()), 'A paid line is not in the queue.');
        $count = $queue->count();
        $as = $this->asInstructor($teacher);
        foreach ([$waiting, $approved, $paid] as $line) {
            $this->ask($line, $as)->assertStatus(200);
        }

        $this->assertSame($count + 1, $queue->count(), 'Only the paid line is added: the others were in it already, one item each.');
        $items = array_values(array_filter($queue->items(), static fn (QueueFact $item): bool => in_array($item->recordId->value, [$waiting->public_id, $approved->public_id, $paid->public_id], true)));
        $this->assertCount(3, $items);
        $facts = [];
        foreach ($items as $item) {
            $facts[$item->recordId->value] = [$item->instructorEarning?->status->value, $item->instructorEarning?->questioned];
        }
        $this->assertSame([$waiting->public_id => ['waiting', true], $approved->public_id => ['approved', true], $paid->public_id => ['paid', true]], $facts);
        foreach ([$waiting, $approved, $paid] as $line) {
            $this->answer($line, $treasurerAs)->assertStatus(200);
        }
        $this->assertNull($queue->find($paid->publicId()), 'The paid line leaves once answered.');
        $this->assertFalse($queue->find($waiting->publicId())?->instructorEarning?->questioned, 'A waiting line stays, no longer questioned.');
        $this->assertFalse($queue->find($approved->publicId())?->instructorEarning?->questioned, 'An owed line stays, no longer questioned.');
        $this->assertSame($count, $queue->count());
    }

    public function test_the_list_of_lines_gives_the_questioned_ones_the_latest_question_first(): void
    {
        $teacher = $this->people->withSignIn();
        [, $older] = $this->taughtLine($teacher, 1000);
        [, $newer] = $this->taughtLine($teacher, 2000);
        [, $untouched] = $this->taughtLine($teacher, 3000);
        [, $answered] = $this->taughtLine($teacher, 4000);
        $as = $this->asInstructor($teacher);
        [, $treasurerAs] = $this->treasurer();
        $this->ask($answered, $as)->assertStatus(200);
        $this->answer($answered, $treasurerAs)->assertStatus(200);
        $this->ask($newer, $as)->assertStatus(200);
        $this->ask($older, $as)->assertStatus(200);
        $base = '/api/v1/instructorEarnings?personId='.$teacher->public_id;

        $questioned = $this->callOperation('GET', $base.'&questioned=true&limit=1', headers: $treasurerAs)->assertStatus(200);
        $this->assertSame([$older->public_id], array_column((array) $questioned->json('items'), 'id'), 'The latest question first.');
        $next = $this->callOperation('GET', $base.'&questioned=true&limit=1&cursor='.$questioned->json('nextCursor'), headers: $treasurerAs)->assertStatus(200);
        $this->assertSame([$newer->public_id], array_column((array) $next->json('items'), 'id'));
        $this->assertNull($next->json('nextCursor'));
        $others = $this->callOperation('GET', $base.'&questioned=false', headers: $treasurerAs)->assertStatus(200);
        $this->assertSame([$untouched->public_id, $answered->public_id], array_column((array) $others->json('items'), 'id'));
        $this->assertSame(self::ANSWER, $others->json('items.1.question.answer'));
        $this->assertNull($others->json('items.0.question'));
    }

    public function test_a_page_of_lines_with_questions_is_read_in_as_many_statements_however_many(): void
    {
        $teacher = $this->people->withSignIn();
        $as = $this->asInstructor($teacher);
        [, $treasurerAs] = $this->treasurer();
        $lines = [];
        foreach ([1, 2, 3, 4] as $index) {
            [, $lines[$index]] = $this->taughtLine($teacher, 1000 * $index);
            $this->ask($lines[$index], $as)->assertStatus(200);
        }
        $this->answer($lines[2], $treasurerAs)->assertStatus(200);
        $made = KeysAlone::make($this->app, $this->people, [Permission::MoneyInstructorPayManage, Permission::MembersPersonView]);
        $this->answer($lines[3], KeysAlone::headers($made))->assertStatus(200);
        $answers = $this->app->make(InstructorEarningAnswers::class);
        $answers->of([$lines[3]]);

        $this->assertSame($this->statementsOf(static fn (): array => $answers->of([$lines[3]])), $this->statementsOf(static fn (): array => $answers->of(array_values($lines))));
        $queue = $this->app->make(InstructorPayQueue::class);
        $fewer = $this->statementsOf(static fn (): array => $queue->items());
        $this->taughtLine($this->people->withSignIn(), 700);
        [, $more] = $this->taughtLine($teacher, 900, approved: false);
        $this->ask($more, $as)->assertStatus(200);
        $this->assertSame($fewer, $this->statementsOf(static fn (): array => $queue->items()));
    }

    public function test_a_question_open_or_answered_leaves_the_amount_the_approval_and_the_payment_of_its_line_as_they_would_be_without_it(): void
    {
        foreach (['open', 'answered'] as $case) {
            $teacher = $this->people->withSignIn();
            [$asked, $askedLine] = $this->taughtLine($teacher, 5000, approved: false);
            [$plain, $plainLine] = $this->taughtLine($teacher, 5000, approved: false);
            [, $treasurerAs] = $this->treasurer();
            $this->ask($askedLine, $this->asInstructor($teacher))->assertStatus(200);
            if ($case === 'answered') {
                $this->answer($askedLine, $treasurerAs)->assertStatus(200);
            }
            $question = $this->questionNow($askedLine);
            $this->assertSameMoney($asked, $plain, $question, "{$case}: asked");

            $this->approveLine($askedLine);
            $this->approveLine($plainLine);
            $this->assertSameMoney($asked, $plain, $question, "{$case}: approved");
            $this->setTo($askedLine, 4000, $treasurerAs)->assertStatus(201);
            $this->setTo($plainLine, 4000, $treasurerAs)->assertStatus(201);
            $this->assertSameMoney($asked, $plain, $question, "{$case}: corrected");
            $payments = [];
            foreach ([$asked, $plain] as $event) {
                $payments[] = (string) $this->record($teacher, $this->earningsOf($event)[$teacher->id], $treasurerAs)->assertStatus(201)->assertJsonPath('amount.amount', 4000)->json('id');
            }
            $this->assertSameMoney($asked, $plain, $question, "{$case}: paid");
            foreach ($payments as $paymentId) {
                $this->voidPayment($paymentId, $treasurerAs)->assertStatus(201);
            }
            $this->assertSameMoney($asked, $plain, $question, "{$case}: voided");
        }
    }

    public function test_the_instructor_who_asked_sees_who_answered_only_where_they_may_see_that_person_and_never_a_keys_id(): void
    {
        $teacher = $this->people->withSignIn();
        [, $byPerson] = $this->taughtLine($teacher);
        [, $byKey] = $this->taughtLine($teacher);
        $as = $this->asInstructor($teacher);
        $this->ask($byPerson, $as)->assertStatus(200);
        $this->ask($byKey, $as)->assertStatus(200);
        [$treasurer, $treasurerAs] = $this->treasurer();
        $made = KeysAlone::make($this->app, $this->people, [Permission::MoneyInstructorPayManage, Permission::MembersPersonView]);
        $this->answer($byPerson, $treasurerAs)->assertStatus(200);
        $this->answer($byKey, KeysAlone::headers($made))->assertStatus(200);

        $own = $this->ownQuestionOf($byPerson, $as);
        $this->assertSame([self::ANSWER, null], [$own['answer'], $own['answeredBy']], 'An instructor who may not see the treasurer reads the answer and no name.');
        $this->assertArrayNotHasKey('answeredByIntegrationKeyId', $this->ownQuestionOf($byKey, $as), 'A key\'s id is never given to the instructor.');
        $this->assertNull($this->ownQuestionOf($byKey, $as)['answeredBy']);
        [, $seeing] = $this->signedInWithPersonalToken([Permission::MembersPersonView], person: $teacher);
        $this->assertSame(['id' => $treasurer->public_id, 'name' => $treasurer->display_name], ApiTestCase::withoutTags($this->ownQuestionOf($byPerson, $seeing)['answeredBy']), 'Where they may see the treasurer, they read the name.');
        $this->assertSame(['id' => $treasurer->public_id, 'name' => $treasurer->display_name], ApiTestCase::withoutTags($this->listedQuestionOf($byPerson, $treasurerAs)['answeredBy']));
        $this->assertArrayNotHasKey('answeredByIntegrationKeyId', $this->listedQuestionOf($byKey, $treasurerAs), 'The treasurer reads a key\'s id only with the permission to see keys.');
    }

    public function test_the_database_holds_a_line_to_one_question_without_an_answer(): void
    {
        $teacher = $this->people->withSignIn();
        [, $line] = $this->taughtLine($teacher);
        $this->ask($line, $this->asInstructor($teacher))->assertStatus(200);

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function () use ($line, $teacher): void {
                DB::table('instructor_earning_questions')->insert(['public_id' => bin2hex(random_bytes(11)), 'instructor_earning_id' => $line->id, 'note' => 'Again.', 'asked_by_person_id' => $teacher->id, 'created_at' => now(), 'updated_at' => now()]);
            });
            $this->fail('A second question without an answer is refused.');
        } catch (QueryException $refused) {
            $this->assertStringContainsString('instructor_earning_questions_one_open', $refused->getMessage());
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_merge_moves_who_asked_and_who_answered_and_a_question_is_changed_only_by_its_one_answer(): void
    {
        $teacher = $this->people->withSignIn();
        [, $line] = $this->taughtLine($teacher);
        $this->ask($line, $this->asInstructor($teacher))->assertStatus(200);
        [$treasurer, $treasurerAs] = $this->treasurer();
        $this->answer($line, $treasurerAs)->assertStatus(200);
        $question = $this->stored(InstructorEarningQuestion::class)->where('instructor_earning_id', $line->id)->sole();
        $kept = $this->people->person();
        $keptTreasurer = $this->people->person();

        DB::transaction(function () use ($teacher, $kept, $treasurer, $keptTreasurer): void {
            $holder = $this->app->make(InstructorEarningReferenceHolder::class);
            $holder->moveReferences(new PersonMerge($teacher, $kept, null));
            $holder->moveReferences(new PersonMerge($treasurer, $keptTreasurer, null));
        });

        $moved = $this->stored(InstructorEarningQuestion::class)->whereKey($question->id)->sole();
        $this->assertSame([$kept->id, $keptTreasurer->id], [$moved->asked_by_person_id, $moved->answered_by_person_id]);
        $writes = [
            'a note changed' => fn (): bool => $this->stored(InstructorEarningQuestion::class)->whereKey($question->id)->sole()->fill(['note' => 'Changed.'])->save(),
            'an answer given again' => function (): bool {
                $again = $this->stored(InstructorEarningQuestion::class)->whereNotNull('answered_at')->orderByDesc('id')->firstOrFail();
                $again->answerOnce('Another answer.', ['answered_by_person_id' => null, 'answered_by_integration_key_id' => null], now()->toImmutable());

                return true;
            },
            'a question removed' => fn (): ?bool => $this->stored(InstructorEarningQuestion::class)->whereKey($question->id)->sole()->delete(),
        ];
        foreach ($writes as $what => $write) {
            try {
                DB::transaction($write);
                $this->fail("{$what}.");
            } catch (AuditPathViolation) {
            }
        }
        $this->assertSame(self::ANSWER, $this->stored(InstructorEarningQuestion::class)->whereKey($question->id)->sole()->answer);
    }

    public function test_while_the_migration_is_pending_nothing_is_questioned(): void
    {
        $teacher = $this->people->withSignIn();
        [, $line] = $this->taughtLine($teacher, 5000);
        $as = $this->asInstructor($teacher);
        [, $treasurerAs] = $this->treasurer();
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('DROP TABLE instructor_earning_questions');
            });
            $this->app->instance(PayArrangementTables::class, new PayArrangementTables($this->app->make(ConnectionResolverInterface::class)));

            $this->ask($line, $as)->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't ask about a line until the update finishes.");
            $this->answer($line, $treasurerAs)->assertStatus(404);
            $this->callOperation('GET', '/api/v1/instructorEarnings?personId='.$teacher->public_id, headers: $treasurerAs)->assertStatus(200)->assertJsonPath('items.0.question', null);
            $this->callOperation('GET', '/api/v1/instructorEarnings?personId='.$teacher->public_id.'&questioned=true', headers: $treasurerAs)->assertStatus(200)->assertJsonCount(0, 'items');
            $this->assertFalse($this->app->make(InstructorPayQueue::class)->find($line->publicId())?->instructorEarning?->questioned);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * That two classes of one instructor, one with a question on its line and one with none, stand alike in
     * money: the type, amount, status and payment of each of their lines, and that the question is as it was.
     *
     * @param  Event  $asked  The class whose line is questioned.
     * @param  Event  $plain  The class with no question.
     * @param  array<string, mixed>  $question  The question as it stood.
     * @param  string  $stage  What was just done.
     */
    private function assertSameMoney(Event $asked, Event $plain, array $question, string $stage): void
    {
        $money = static fn (array $lines): array => array_map(static fn (array $line): array => [$line['type'], $line['amount'], $line['status'], $line['payment'] !== null], $lines);
        $askedLines = $this->listed($asked);
        $this->assertSame($money($this->listed($plain)), $money($askedLines), $stage);
        $this->assertSame($this->totalsOf($plain), $this->totalsOf($asked), $stage);
        $this->assertSame(count($this->stored(InstructorEarningApproval::class)->whereIn('instructor_earning_id', $this->stored(InstructorEarning::class)->where('event_id', $plain->id)->select('id'))->get()), count($this->stored(InstructorEarningApproval::class)->whereIn('instructor_earning_id', $this->stored(InstructorEarning::class)->where('event_id', $asked->id)->select('id'))->get()), $stage);
        $line = $this->stored(InstructorEarning::class)->where('event_id', $asked->id)->orderBy('id')->firstOrFail();
        $this->assertSame($question, $this->questionNow($line), "{$stage}: the question is as it was.");
    }

    /**
     * A line's question as it is stored now.
     *
     * @param  InstructorEarning  $line  The line.
     * @return array<string, mixed>
     */
    private function questionNow(InstructorEarning $line): array
    {
        $question = $this->stored(InstructorEarningQuestion::class)->where('instructor_earning_id', $line->id)->sole();

        return ['note' => $question->note, 'answer' => $question->answer, 'answeredAt' => $question->answered_at?->format(DATE_RFC3339_EXTENDED), 'answeredBy' => $question->answered_by_person_id, 'updatedAt' => $question->updated_at->format(DATE_RFC3339_EXTENDED)];
    }

    /**
     * The latest question of a line as its instructor reads it in their own list.
     *
     * @param  InstructorEarning  $line  The line.
     * @param  array<string, string>  $as  The instructor's headers.
     * @return array<string, mixed>
     */
    private function ownQuestionOf(InstructorEarning $line, array $as): array
    {
        $person = (string) $this->stored(Person::class)->whereKey($line->person_id)->value('public_id');
        $items = (array) $this->callOperation('GET', '/api/v1/people/'.$person.'/instructorEarnings', headers: $as)->assertStatus(200)->json('items');
        $found = array_values(array_filter($items, static fn (array $item): bool => $item['id'] === $line->public_id));
        $this->assertCount(1, $found);

        /** @var array<string, mixed> */
        return $found[0]['question'];
    }

    /**
     * The latest question of a line as the list of every line gives it to a caller.
     *
     * @param  InstructorEarning  $line  The line.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, mixed>
     */
    private function listedQuestionOf(InstructorEarning $line, array $as): array
    {
        $items = (array) $this->callOperation('GET', '/api/v1/instructorEarnings?personId='.$this->stored(Person::class)->whereKey($line->person_id)->value('public_id'), headers: $as)->assertStatus(200)->json('items');
        $found = array_values(array_filter($items, static fn (array $item): bool => $item['id'] === $line->public_id));
        $this->assertCount(1, $found);

        /** @var array<string, mixed> */
        return $found[0]['question'];
    }

    /**
     * Who answered a line's question: the person and the key.
     *
     * @param  InstructorEarning  $line  The line.
     * @return array{0: ?int, 1: ?int}
     */
    private function answerers(InstructorEarning $line): array
    {
        $question = $this->stored(InstructorEarningQuestion::class)->where('instructor_earning_id', $line->id)->sole();

        return [$question->answered_by_person_id, $question->answered_by_integration_key_id];
    }

    /**
     * That the newest audit entry of a record names the key as its actor, and no person.
     *
     * @param  string  $recordId  The record's public id.
     * @param  MadeKey  $made  The key.
     */
    private function assertActorIsTheKey(string $recordId, MadeKey $made): void
    {
        $entry = DB::table('audit_entries')->where('record_public_id', $recordId)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry, $recordId);
        $this->assertSame(['integrationKey', $made->key->public_id, null], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id], $recordId);
    }
}
