<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Services\People\PersonReadAnswer;
use App\Support\Api\Caller;
use App\Support\Api\ResolvedPath;
use Database\Fixtures\CallerFixture;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\QueryExecuted;

/**
 * The rows the check of a guarded write of a person takes (docs/design.md API-26, MEM-14): the person written
 * about and the caller's own person, in row-key order, as the people part's writers take them, whichever of the
 * two has the lower key.
 */
final class PersonCheckLocksTest extends PeopleOperationsTestCase
{
    public function test_the_check_holds_the_caller_and_the_person_in_key_order_when_the_caller_comes_first(): void
    {
        $caller = $this->staff(Level::Manage, [Permission::MembersPersonSuspend, Permission::MembersPersonReinstate]);
        $person = $this->person();

        $this->assertSame([[$caller->id, 'for share'], [$person->id, 'for no key update']], $this->locksTaken($person, $caller));
    }

    public function test_the_check_holds_the_caller_and_the_person_in_key_order_when_the_person_comes_first(): void
    {
        $person = $this->person();
        $caller = $this->staff(Level::Manage, [Permission::MembersPersonSuspend, Permission::MembersPersonReinstate]);

        $this->assertSame([[$person->id, 'for no key update'], [$caller->id, 'for share']], $this->locksTaken($person, $caller));
    }

    /**
     * The people rows the check locks, in the order it locks them, each with its mode.
     *
     * @param  Person  $person  The person written about.
     * @param  Person  $by  The person calling.
     * @return list<array{0: int, 1: string}>
     */
    private function locksTaken(Person $person, Person $by): array
    {
        $caller = $this->asSomeone(fn (): Caller => $this->app->make(CallerFixture::class)->caller($by));
        $locks = [];
        $connection = $this->app->make(ConnectionInterface::class);
        $connection->listen(static function (QueryExecuted $query) use (&$locks): void {
            if (preg_match('/from "people" .* (for share|for no key update)$/', $query->sql, $mode) === 1) {
                $locks[] = [(int) $query->bindings[0], $mode[1]];
            }
        });
        $answer = $connection->transaction(fn (): ?object => $this->app->make(PersonReadAnswer::class)->lockAndAnswer(new ResolvedPath([PersonReadAnswer::PARAMETER => $person], [$person->public_id]), $caller));
        $this->assertNotNull($answer, 'The caller is given the person.');

        return $locks;
    }
}
