<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\GuardedWrites;

/**
 * Setting a program's or a session's pay arrangement, and clearing a class's, take the tag of the program or the
 * class, whose read gives the arrangement (docs/design.md API-26, PAY-19), the clock stopped: each is refused
 * without the tag, and from a tag another admin's arrangement moved past, with nothing written and no audit
 * entry, and taken from the current one, answering the arrangement as it now stands.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class PayArrangementTagsTest extends InstructorPayTestCase
{
    use GuardedWrites;

    public function test_each_setting_and_clearing_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->payAdmin();
        [, $other] = $this->payAdmin();

        $this->assertRefusedWithoutTag($this->writes($other), $as);
        $this->assertStaleRefusedAndCurrentTaken($this->writes($other), $as);
    }

    /**
     * Each guarded write of an arrangement, on a class of its own and its program.
     *
     * @param  array<string, string>  $other  The headers of the admin who sets an arrangement meanwhile.
     * @return array<string, array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed, answersOther: bool}>
     */
    private function writes(array $other): array
    {
        $program = fn (): string => '/api/v1/programs/'.$this->programOf($this->taughtClass()[0])->public_id;
        $session = fn (): string => '/api/v1/sessions/'.$this->taughtClass()[0]->public_id;
        $arranged = function () use ($session, $other): string {
            $read = $session();
            $this->callOperationFromRead('PUT', $read.'/payArrangement', ['type' => 'flat', 'amount' => $this->amount(6000)], $other)->assertStatus(200);

            return $read;
        };
        $meanwhile = function (string $read) use ($other): void {
            $this->callOperationFromRead('PUT', $read.'/payArrangement', ['type' => 'flat', 'amount' => $this->amount(random_int(1000, 9000))], $other)->assertStatus(200);
        };
        $stored = static fn (string $read): array => [
            DB::table('session_pay_arrangements')->whereIn('session_id', DB::table('sessions')->where('public_id', basename($read))->select('id'))->get()->map(static fn (object $row): array => (array) $row)->all(),
            DB::table('program_pay_arrangements')->whereIn('program_id', DB::table('programs')->where('public_id', basename($read))->select('id'))->get()->map(static fn (object $row): array => (array) $row)->all(),
        ];
        $set = fn (string $method): \Closure => fn (string $read, array $headers): TestResponse => $this->callOperation($method, $read.'/payArrangement', $method === 'PUT' ? ['type' => 'hourly', 'amount' => $this->amount(2500), 'hours' => 'scheduled'] : null, $headers);

        return [
            'setProgramPayArrangement' => ['record' => $program, 'write' => $set('PUT'), 'meanwhile' => $meanwhile, 'stored' => $stored, 'answersOther' => true],
            'setSessionPayArrangement' => ['record' => $session, 'write' => $set('PUT'), 'meanwhile' => $meanwhile, 'stored' => $stored, 'answersOther' => true],
            'clearSessionPayArrangement' => ['record' => $arranged, 'write' => $set('DELETE'), 'meanwhile' => $meanwhile, 'stored' => $stored, 'answersOther' => true],
        ];
    }
}
