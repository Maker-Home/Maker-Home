<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Enums\Sessions\SessionPriceFor;

/**
 * What a session is, who can come and what it costs, as it is read at this moment (docs/design.md EVT-1,
 * EVT-2, EVT-6, EVT-43, R570, P6): its title, its text, its categories, who can come, whether its place's
 * agreements are asked, its pricing levels and its seats. They are its program's until it is over or
 * canceled, and then what it ran at, recorded on it once. The prices of each level and the seats
 * are as how a person comes and who it is for leave them ({@see SessionDetails::pricesOf()}). The tax class each
 * level's seat and materials fee are set apart in (PAY-67) is on the level: a line already priced keeps the
 * class it was priced in (PAY-66).
 */
final readonly class SessionRuleSet
{
    /**
     * @param  string  $title  What it is called: its program's name, or the name it ran under.
     * @param  string  $description  Markdown, as a document's text is written (CNT-7).
     * @param  list<int>  $categoryKeys  The row keys of its categories, in the order they were named.
     * @param  WhoCanCome  $whoCanCome  Who can come.
     * @param  bool  $agreementsAsked  Whether it asks the agreements required for classes and events and those the place it is held in requires (its program's documents are asked either way): its program's, always for a class (EVT-1).
     * @param  ProgramDetails  $program  Its program.
     * @param  ?int  $seats  How many people may attend, an instructor never among them; null for no limit.
     * @param  list<PricingLevelDetails>  $pricingLevels  Its pricing levels, those offered first in their order, then the retired, each priced as the rule leaves it.
     * @param  ?int  $pricingLevelChangeHoursBefore  Until how many hours before it starts a person changes the pricing level of their own registration, in force: its program's, the setting sessionPricingLevelChangeHoursBefore's where it states no hours and allows a change; null where a person may not (EVT-44).
     * @param  bool  $keepsMaterialsFee  Whether a person's cancel after the full-refund deadline keeps the materials fee, in force: its program's, or the setting sessionKeepsMaterialsFee's where it states none (EVT-7).
     */
    public function __construct(
        public string $title,
        public string $description,
        public array $categoryKeys,
        public WhoCanCome $whoCanCome,
        public bool $agreementsAsked,
        public ProgramDetails $program,
        public ?int $seats,
        public array $pricingLevels,
        public ?int $pricingLevelChangeHoursBefore = null,
        public bool $keepsMaterialsFee = false,
    ) {}

    /**
     * The levels offered to anyone new: those not retired, in their order.
     *
     * @return list<PricingLevelDetails>
     */
    public function offered(): array
    {
        return array_values(array_filter($this->pricingLevels, static fn (PricingLevelDetails $level): bool => ! $level->retired));
    }

    /**
     * Whether it limits its seats by numbers on its levels, so a person waits for a level and not for the
     * session (EVT-43, EVT-31).
     */
    public function limitedByLevels(): bool
    {
        return SessionDetails::limitedByLevels($this->offered());
    }

    /**
     * The levels a person waits for, where it limits its seats by them: those offered with a number.
     *
     * @return list<PricingLevelDetails>
     */
    public function levelsWithLists(): array
    {
        return array_values(array_filter($this->offered(), static fn (PricingLevelDetails $level): bool => $level->limit !== null));
    }

    /**
     * Whether it offers several levels, so that a person chooses one and a page names it.
     */
    public function several(): bool
    {
        return count($this->offered()) > 1;
    }

    /**
     * The level of an id, retired or not; null for an id of none of its levels.
     *
     * @param  string  $id  The level's public id.
     */
    public function level(string $id): ?PricingLevelDetails
    {
        foreach ($this->pricingLevels as $level) {
            if ($level->id === $id) {
                return $level;
            }
        }

        return null;
    }

    /**
     * The level of a row key, retired or not; null for a key of none of its levels.
     *
     * @param  int  $key  The level's row key.
     */
    public function levelOfKey(int $key): ?PricingLevelDetails
    {
        foreach ($this->pricingLevels as $level) {
            if ($level->key === $key) {
                return $level;
            }
        }

        return null;
    }

    /**
     * The level a person takes where none is named: its first offered, which is the one where it offers one.
     *
     * @throws \LogicException When it offers none, which a record never does.
     */
    public function first(): PricingLevelDetails
    {
        return $this->offered()[0] ?? throw new \LogicException('An event offers one pricing level at least.');
    }

    /**
     * The least a person priced so would pay for a seat with its materials, among the levels offered that
     * are not left out; null where every level is left out.
     *
     * @param  SessionPriceFor  $for  Which price the person pays.
     * @param  list<int>  $leftOut  The row keys of the levels left out, as those sold out.
     */
    public function lowest(SessionPriceFor $for, array $leftOut = []): ?PricingLevelDetails
    {
        $lowest = null;
        foreach ($this->offered() as $level) {
            if (! in_array($level->key, $leftOut, true) && ($lowest === null || $level->total($for) < $lowest->total($for))) {
                $lowest = $level;
            }
        }

        return $lowest;
    }
}
