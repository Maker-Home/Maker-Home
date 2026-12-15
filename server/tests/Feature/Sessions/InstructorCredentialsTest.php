<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\TaughtRecords;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionInstructors;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * What the relationship `instructor` gives by the credential a caller came with (docs/design.md EVT-11,
 * PRM-8, PRM-12, PRM-15, SEC-2): a token issued for one record, a link's or a hand-over's, and a key alone
 * never reach a class through it; while the second factor is not live the refusal says what an
 * instructor must do and names no role; and the answer a list asks for each of its classes keeps to
 * forRecord's, stamps no role as used, and asks who teaches once for the list.
 */
final class InstructorCredentialsTest extends SessionsTestCase
{
    private Authorizer $authorizer;

    private TaughtRecords $taught;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->authorizer = $this->app->make(Authorizer::class);
        $this->taught = $this->app->make(TaughtRecords::class);
    }

    public function test_a_token_issued_for_one_record_and_a_key_alone_never_reach_a_class_through_teaching_it(): void
    {
        $own = $this->aClass();
        $teacher = $this->people->withSignIn();
        $this->teach($own, [$teacher]);
        $link = new Caller(CredentialType::Link, $teacher->publicId(), $this->unknownId(), [TokenScope::ManageRegistrationLink]);
        $handOver = new Caller(CredentialType::HandOver, $teacher->publicId(), $this->unknownId(), [TokenScope::HandOver]);
        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->unknownId());

        foreach (['a link' => $link, 'a hand-over' => $handOver, 'a key alone' => $key] as $what => $caller) {
            $result = $this->authorizer->checkRecord($caller, Permission::EventsSessionMineSubmitAttendance, $own);
            $this->assertInstanceOf(Refusal::class, $result, $what);
            $this->assertNotSame('secondFactorNeeded', $result->code->value, $what.' is told nothing of a second factor.');
            $this->assertSame([], $this->taught->listGranted($caller, Permission::EventsSessionSubmitAttendance, [$own]), $what);
        }
    }

    public function test_while_the_second_factor_is_not_live_the_refusal_says_what_an_instructor_must_do_and_names_no_role(): void
    {
        $own = $this->aClass();
        $teacher = $this->people->withSignIn();
        $this->teach($own, [$teacher]);

        $result = $this->authorizer->checkRecord($this->callers->caller($teacher, secondFactor: false), Permission::EventsSessionMineSubmitAttendance, $own);

        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame('secondFactorNeeded', $result->code->value);
        $this->assertStringContainsString('take attendance for a class you teach', $result->message);
        $this->assertStringNotContainsStringIgnoringCase('role', $result->message);
    }

    public function test_the_answer_for_a_list_keeps_to_each_records_answer(): void
    {
        $own = $this->aClass(2);
        $other = $this->aClass(5);
        $teacher = $this->people->withSignIn();
        $this->teach($own, [$teacher]);
        [$admin] = $this->signedIn([Permission::EventsSessionSubmitAttendance]);

        $this->assertSame([$own], $this->taught->listGranted($this->callers->caller($teacher), Permission::EventsSessionSubmitAttendance, [$own, $other]));
        $this->assertSame([], $this->taught->listGranted($this->callers->caller($teacher, secondFactor: false), Permission::EventsSessionSubmitAttendance, [$own, $other]));
        $this->assertSame([$own], $this->taught->listGranted($this->callers->personalTokenCaller($teacher), Permission::EventsSessionSubmitAttendance, [$own, $other]), 'A personal token of the teacher, who has a factor set up.');
        $this->assertSame([$own, $other], $this->taught->listGranted($this->callers->caller($admin), Permission::EventsSessionSubmitAttendance, [$own, $other]));
        $this->assertSame([], $this->taught->listGranted($this->callers->caller($this->people->withSignIn()), Permission::EventsSessionSubmitAttendance, [$own, $other]));
    }

    public function test_the_answer_for_a_list_stamps_no_role_as_used(): void
    {
        $own = $this->aClass();
        [$admin] = $this->signedIn([Permission::EventsSessionSubmitAttendance]);
        $before = DB::table('role_grant_uses')->count();

        $this->assertSame([$own], $this->taught->listGranted($this->callers->caller($admin), Permission::EventsSessionSubmitAttendance, [$own]));

        $this->assertSame($before, DB::table('role_grant_uses')->count());
    }

    /**
     * A published session open to everyone, some days from now.
     *
     * @param  int  $days  How many days from now it starts.
     */
    private function aClass(int $days = 3): Session
    {
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(0));

        return $this->sessions->event('A class', [$this->ground->category()], self::elsewhere(), $this->at($days), ['programId' => $program->id]);
    }

    /**
     * Set who teaches a class, as the events part sets it.
     *
     * @param  Session  $session  The class.
     * @param  list<Person>  $people  Who teaches it.
     */
    private function teach(Session $session, array $people): void
    {
        $this->onProgramList($session, $people);
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, $people));
    }
}
