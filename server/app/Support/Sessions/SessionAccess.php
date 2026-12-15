<?php

declare(strict_types=1);

namespace App\Support\Sessions;

/**
 * What a registration for a session lets its holder into (docs/design.md EVT-34, D122, D285): the areas
 * whose readers it opens, the tools with whether each waits for an instructor, the window around the
 * session, whether an outside door waits for an instructor, and how long each area's door is kept unlocked
 * by itself, and how long each tool is kept switched on for anyone (EVT-39). One shape wherever it is stated or read: a
 * program states it as a usual arrangement, which a class takes when it is made (R392), and an event holds
 * its own. It is what an admin set and decides nothing: who may enter is the access decision's alone (P5).
 * With no area and no tool, it opens nothing.
 */
final readonly class SessionAccess
{
    /** The window before a session starts and after it ends that a new arrangement starts with, in seconds. */
    public const int STARTING_WINDOW_SECONDS = 900;

    /** The longest window before a session starts or after it ends, in seconds: two hours. */
    public const int MOST_WINDOW_SECONDS = 7200;

    /** The most areas, and the most tools, one arrangement names. */
    public const int MOST_DESTINATIONS = 25;

    /**
     * @param  list<int>  $areaKeys  The row keys of the areas, each once.
     * @param  array<int, bool>  $tools  Whether each tool waits for an instructor first, by the tool's row key.
     * @param  int  $startsBeforeSeconds  How long before the session starts the window opens, 0 to {@see MOST_WINDOW_SECONDS}.
     * @param  int  $endsAfterSeconds  How long after the session ends the window closes, 0 to {@see MOST_WINDOW_SECONDS}.
     * @param  bool  $instructorFirstAtOutsideDoors  Whether an outside door waits for an instructor of the class (D122).
     * @param  array<int, int>  $unlockSeconds  How long each area's door is kept unlocked by itself, in seconds from the opening of the window before the session, by the area's row key, each one of `$areaKeys`; an area not here stays locked (EVT-39).
     * @param  array<int, int>  $toolUnlockSeconds  How long each tool is kept switched on for anyone, in seconds from the opening of the window before the session, by the tool's row key, each one of `$tools`; a tool not here stays locked (EVT-39).
     */
    public function __construct(
        public array $areaKeys,
        public array $tools,
        public int $startsBeforeSeconds,
        public int $endsAfterSeconds,
        public bool $instructorFirstAtOutsideDoors,
        public array $unlockSeconds = [],
        public array $toolUnlockSeconds = [],
    ) {}

    /**
     * What a new arrangement starts with: no area, no tool, a quarter of an hour either side, an outside
     * door that waits for an instructor, and no door kept unlocked.
     */
    public static function starting(): self
    {
        return new self([], [], self::STARTING_WINDOW_SECONDS, self::STARTING_WINDOW_SECONDS, true);
    }

    /**
     * Whether two arrangements say the same, whatever order their places are in.
     *
     * @param  self  $other  The other arrangement.
     */
    public function sameAs(self $other): bool
    {
        $areas = $this->areaKeys;
        $otherAreas = $other->areaKeys;
        sort($areas);
        sort($otherAreas);
        $tools = $this->tools;
        $otherTools = $other->tools;
        ksort($tools);
        ksort($otherTools);

        $unlocks = $this->unlockSeconds;
        $otherUnlocks = $other->unlockSeconds;
        ksort($unlocks);
        ksort($otherUnlocks);
        $toolUnlocks = $this->toolUnlockSeconds;
        $otherToolUnlocks = $other->toolUnlockSeconds;
        ksort($toolUnlocks);
        ksort($otherToolUnlocks);

        return $areas === $otherAreas && $tools === $otherTools && $this->startsBeforeSeconds === $other->startsBeforeSeconds
            && $this->endsAfterSeconds === $other->endsAfterSeconds && $this->instructorFirstAtOutsideDoors === $other->instructorFirstAtOutsideDoors
            && $unlocks === $otherUnlocks && $toolUnlocks === $otherToolUnlocks;
    }

    /**
     * The same arrangement with no door or tool kept unlocked: what a class an import brings published takes, so
     * an import never unlocks a door (EVT-39).
     */
    public function withoutUnlocks(): self
    {
        return new self($this->areaKeys, $this->tools, $this->startsBeforeSeconds, $this->endsAfterSeconds, $this->instructorFirstAtOutsideDoors);
    }
}
