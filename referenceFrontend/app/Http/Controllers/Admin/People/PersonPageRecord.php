<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Person;
use App\ApiClient\PersonInclude;
use App\ApiClient\Refusal;
use App\Contracts\PooledReader;

/**
 * The person an admin's page of a person shows (readPerson), with the includes its cards draw. It is the
 * page's first round: every other read of the page needs its answer, to know whether the caller may make
 * it, by what they are to the person, and what the record says there is to read. The page says which
 * person it shows and which includes its sections draw ({@see self::open()}, {@see self::include()}) before
 * it asks ({@see self::ask()}); the readers of the sections' cards then read the record from that call.
 *
 * It is bound for the request, and opening it forgets what an earlier opening asked.
 */
final class PersonPageRecord implements PooledReader
{
    /** The person's id; null before the page opens it. */
    private ?string $personId = null;

    /** @var list<PersonInclude> The includes the page draws, in the order named. */
    private array $includes = [];

    /** @var ?PendingCall<Person> readPerson added to the request's pool; null where it was not. */
    private ?PendingCall $pending = null;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(private readonly ApiPool $pool) {}

    /**
     * Say which person the page shows, forgetting what was asked before.
     *
     * @param  string  $personId  The person's id, from the path.
     */
    public function open(string $personId): void
    {
        $this->personId = $personId;
        $this->includes = [];
        $this->pending = null;
    }

    /**
     * Say which includes the page draws, before the record is asked for.
     *
     * @param  PersonInclude  ...$includes  The includes.
     */
    public function include(PersonInclude ...$includes): void
    {
        foreach ($includes as $include) {
            if (! in_array($include, $this->includes, true)) {
                $this->includes[] = $include;
            }
        }
    }

    /**
     * Ask for the person, with the includes the page draws, in the request's pool, once.
     *
     * @throws \LogicException When the page has not said which person it shows.
     */
    #[\Override]
    public function ask(): void
    {
        if ($this->pending !== null) {
            return;
        }
        $personId = $this->personId ?? throw new \LogicException('The page has not said which person it shows.');
        $includes = implode(',', array_map(static fn (PersonInclude $include): string => $include->value, $this->includes));
        $this->pending = $this->pool->readPerson($personId, $includes === '' ? null : $includes);
    }

    /**
     * The person as the API answers them for this caller, or its refusal.
     */
    public function person(): Person|Refusal
    {
        $this->ask();

        return ($this->pending ?? throw new \LogicException('The person was not asked for.'))->answer();
    }
}
