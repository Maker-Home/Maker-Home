<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Person;
use App\ApiClient\PersonInclude;
use App\ApiClient\Refusal;
use App\Contracts\PooledReader;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\IncludeStatus;
use App\Support\Api\ShownRefusal;

/**
 * The person an admin's page of a person shows (readPerson), with the includes its cards draw. It is the
 * page's first round: every other read of the page needs its answer, to know whether the caller may make
 * it, by what they are to the person, and what the record says there is to read. The page says which
 * person it shows and which includes its sections draw ({@see self::open()}, {@see self::include()}) before
 * it asks ({@see self::ask()}); the readers of the sections' cards then read the record from that call. A
 * card that pages names its include only for the first page, and asks its list for a later page where the
 * read offers the include ({@see self::offers()}), so it draws one or the other ({@see self::listed()}).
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
     * @param  RefusalsForPeople  $refusals  Makes a later page's refusal fit to show.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly RefusalsForPeople $refusals,
    ) {}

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

    /**
     * Whether the read offers this caller an include, named or not: one it gave, held back or could not
     * give. A card asks its list for a later page only then, since the caller may be given the list.
     *
     * @param  PersonInclude  $include  The include.
     */
    public function offers(PersonInclude $include): bool
    {
        $person = $this->person();

        return $person instanceof Person && IncludeStatus::of($person->includable, $person->includeWaiting, $include) !== null;
    }

    /**
     * A card's list as the page draws it: the later page asked where the address asks for one, or its
     * refusal fit to show; otherwise the first page as the read included it, or why it was not given, as a
     * refusal fit to show; null where the caller may not be given it, which draws no card.
     *
     * @template T of object
     *
     * @param  PersonInclude  $include  The include of the first page.
     * @param  T|null  $given  What the read gave of it.
     * @param  ?PendingCall<T>  $later  The later page asked of its list; null where none was.
     * @param  string  $operation  The list's operation, for the log.
     * @return T|ShownRefusal|null
     */
    public function listed(PersonInclude $include, ?object $given, ?PendingCall $later, string $operation): ?object
    {
        if ($later !== null) {
            $answer = $later->answer();

            return $answer instanceof Refusal ? $this->refusals->forPerson($answer, $operation) : $answer;
        }
        $person = $this->person();
        if (! $person instanceof Person) {
            return null;
        }
        $drawn = ShowPerson::included($person, $include, $given);

        return $drawn instanceof IncludeStatus ? $drawn->shown() : $drawn;
    }
}
