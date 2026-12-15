<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\AccessAreaList;
use App\ApiClient\ApiPool;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\HoldingLimitType;
use App\ApiClient\MailingListViewList;
use App\ApiClient\PendingCall;
use App\ApiClient\ProgramList;
use App\ApiClient\Refusal;
use App\ApiClient\RoleGrant;
use App\ApiClient\UnexpectedAnswer;
use App\Contracts\PooledReader;
use App\Support\Admin\AreaTree;
use App\Support\Admin\PlaceShown;
use App\Support\Admin\Roles\LimitChoices;

/**
 * The records a holding of a role can be limited to, read from the API (docs/design.md PRM-5): the areas
 * the person may see ({@see Places}), drawn as their tree; the programs `listPrograms` answers; and the
 * mailing lists `listMailingLists` answers, one page of the largest size each. Which of them the API
 * answers is the API's: a read that is refused, or whose answer cannot be read, is null, and the form says
 * so in its group. The forms read all three; a list of holdings reads only the types its holdings are
 * limited to, each once. The reads are made together in the request's pool ({@see ApiPool}): a form asks
 * for the three with its own other reads ({@see ask()}) and {@see all()} then reads their answers; a
 * later page of the areas is read after, in turn.
 */
final class RoleLimitChoices implements PooledReader
{
    /** The most programs and mailing lists read: the largest page a list gives (SEC-48). */
    private const int READ = 200;

    /** @var ?PendingCall<AccessAreaList> The first page of the areas, added to the pool; null until asked. */
    private ?PendingCall $areasAsked = null;

    /** @var ?PendingCall<ProgramList> The programs, added to the pool; null until asked. */
    private ?PendingCall $programsAsked = null;

    /** @var ?PendingCall<MailingListViewList> The mailing lists, added to the pool; null until asked. */
    private ?PendingCall $listsAsked = null;

    /**
     * @param  Places  $places  The areas, a later page of which is read in turn.
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private readonly Places $places,
        private readonly ApiPool $pool,
    ) {}

    /**
     * Add the reads of every choice a form offers to the request's pool, once: the first page of the
     * areas, the programs and the mailing lists.
     */
    #[\Override]
    public function ask(): void
    {
        if ($this->areasAsked !== null) {
            return;
        }
        $this->areasAsked = Places::askAreas($this->pool);
        $this->programsAsked = $this->pool->listPrograms(limit: self::READ);
        $this->listsAsked = $this->pool->listMailingLists(limit: self::READ);
    }

    /**
     * Every choice a form offers, from the reads {@see ask()} added, which it adds first where it was not
     * called.
     */
    public function all(): LimitChoices
    {
        $this->ask();
        if ($this->areasAsked === null || $this->programsAsked === null || $this->listsAsked === null) {
            throw new \LogicException('The choices were not asked.');
        }

        return new LimitChoices($this->areas($this->areasAsked), self::named($this->programsAsked), self::named($this->listsAsked));
    }

    /**
     * The records the holdings are limited to, read only for the types they name, together.
     *
     * @param  list<RoleGrant>  $grants  The holdings a page draws.
     */
    public function readForGrants(array $grants): LimitChoices
    {
        $types = [];
        foreach ($grants as $holding) {
            if ($holding->limit !== null && $holding->limit->type instanceof HoldingLimitType) {
                $types[$holding->limit->type->value] = true;
            }
        }
        $areas = isset($types[HoldingLimitType::Area->value]) ? Places::askAreas($this->pool) : null;
        $programs = isset($types[HoldingLimitType::Program->value]) ? $this->pool->listPrograms(limit: self::READ) : null;
        $lists = isset($types[HoldingLimitType::MailingList->value]) ? $this->pool->listMailingLists(limit: self::READ) : null;

        return new LimitChoices(
            $areas !== null ? $this->areas($areas) : null,
            $programs !== null ? self::named($programs) : null,
            $lists !== null ? self::named($lists) : null,
        );
    }

    /**
     * The areas, each with how deep it is drawn, read on from the first page asked; null where a read is
     * refused or cannot be read.
     *
     * @param  PendingCall<AccessAreaList>  $firstPage  The first page of the areas, asked.
     * @return ?list<array{area: PlaceShown, depth: int}>
     */
    private function areas(PendingCall $firstPage): ?array
    {
        try {
            $areas = $this->places->allFrom(HardwareLocationType::Area, $firstPage->answer());
        } catch (UnexpectedAnswer) {
            return null;
        }

        return $areas instanceof Refusal ? null : AreaTree::of($areas)->choicesFor(null)->rows;
    }

    /**
     * Each record's name by its id, in the order the API answers them, from a read asked; null where it is
     * refused or cannot be read.
     *
     * @param  PendingCall<ProgramList>|PendingCall<MailingListViewList>  $asked  The read asked.
     * @return ?array<string, string>
     */
    private static function named(PendingCall $asked): ?array
    {
        try {
            $result = $asked->answer();
        } catch (UnexpectedAnswer) {
            return null;
        }
        if ($result instanceof Refusal) {
            return null;
        }
        $names = [];
        foreach ($result->items as $one) {
            $names[$one->id] = $one->name;
        }

        return $names;
    }
}
