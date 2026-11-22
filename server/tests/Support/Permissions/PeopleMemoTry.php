<?php

declare(strict_types=1);

namespace Tests\Support\Permissions;

use App\Models\People\Person;
use App\Services\Permissions\PeopleMemo;
use App\Support\Api\Caller;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Tests\Support\Api\Operations\ChangeSampleRequest;
use Tests\Support\Api\Operations\RunAgainAnswer;

/**
 * An operation that exists only in the tests: each try asks the memo of the people the permission function
 * reads for the caller's person, which the try finds as the person named for its run, and the first try then
 * fails as a deadlock, so the transaction step runs it again. Each try notes the person the memo gave it.
 */
final class PeopleMemoTry
{
    /** How many times the operation's code ran. */
    public int $runs = 0;

    /** @var list<Person> The person each try finds, by its run from the first. */
    public array $people = [];

    /** @var list<?string> The public id of the person the memo gave each try. */
    public array $seen = [];

    /**
     * Run one try.
     *
     * @param  ChangeSampleRequest  $input  A name, answered back.
     * @param  PeopleMemo  $memo  The memo of the people read for a caller.
     * @param  Container  $container  Gives the call being answered.
     *
     * @throws \PDOException On the first try.
     */
    public function __invoke(ChangeSampleRequest $input, PeopleMemo $memo, Container $container): RunAgainAnswer
    {
        $run = ++$this->runs;
        $found = $this->people[$run - 1] ?? null;
        $this->seen[] = $memo->caller(Caller::of($container->make(Request::class)), static fn (): ?Person => $found)?->public_id;
        if ($run === 1) {
            $failure = new \PDOException('SQLSTATE[40P01]: the test\'s deadlock on purpose');
            $failure->errorInfo = ['40P01', 7, 'the test\'s deadlock on purpose'];

            throw $failure;
        }

        return new RunAgainAnswer($input->name(), $run);
    }
}
