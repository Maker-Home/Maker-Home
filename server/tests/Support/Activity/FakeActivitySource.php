<?php

declare(strict_types=1);

namespace Tests\Support\Activity;

use App\Contracts\Activity\ActivitySource;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Support\Activity\ActivityLine;
use App\Support\Api\MergedBound;

/**
 * A source of activity for tests: it holds its lines in memory, newest first, and its own order of lines
 * at one moment is the order they were given in. It keeps every question asked, and can be made to throw
 * or to write.
 */
final class FakeActivitySource implements ActivitySource
{
    /** @var list<array{personKey: int, bound: MergedBound, limit: int}> Each question asked, in order. */
    public array $asked = [];

    /** @var ?\Closure(): void Something it does when asked, before it answers: a write, or a throw. */
    public ?\Closure $whenAsked = null;

    /**
     * @param  ActivityType  $type  The type it gives.
     * @param  list<Permission>  $permissions  The permissions that show it, as a real source names them: the every-record key first, and its mine twin where it has one.
     * @param  bool  $asksReauthentication  Whether it asks a recent reauthentication.
     * @param  array<int, list<ActivityLine>>  $lines  The lines of each person, by the person's row key, newest first.
     */
    public function __construct(
        private ActivityType $type,
        private array $permissions,
        private bool $asksReauthentication = false,
        private array $lines = [],
    ) {}

    /**
     * Give a person lines; they are put in order, newest first, keeping the order given among lines at one moment.
     *
     * @param  Person  $person  The person.
     * @param  list<ActivityLine>  $lines  The lines.
     */
    public function hold(Person $person, array $lines): void
    {
        $held = [...($this->lines[$person->id] ?? []), ...$lines];
        usort($held, static fn (ActivityLine $a, ActivityLine $b): int => $b->at <=> $a->at);
        $this->lines[$person->id] = $held;
    }

    /**
     * The type it was made with.
     */
    #[\Override]
    public function type(): ActivityType
    {
        return $this->type;
    }

    /**
     * The permissions it was made with.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return $this->permissions;
    }

    /**
     * Whether it was made to ask a reauthentication.
     */
    #[\Override]
    public function isReauthenticationRequired(): bool
    {
        return $this->asksReauthentication;
    }

    /**
     * How many lines the person holds here, after what it does when asked, as a question is.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function count(Person $person): int
    {
        if ($this->whenAsked !== null) {
            ($this->whenAsked)();
        }

        return count($this->lines[$person->id] ?? []);
    }

    /**
     * The person's lines the bound lets through, in its direction, at most the limit: under a mirror,
     * the newer lines, oldest first, in the reverse of the order given among lines at one moment.
     *
     * @param  Person  $person  The person.
     * @param  MergedBound  $bound  Where the lines begin.
     * @param  int  $limit  The most lines.
     * @return list<ActivityLine>
     */
    #[\Override]
    public function listLines(Person $person, MergedBound $bound, int $limit): array
    {
        $this->asked[] = ['personKey' => $person->id, 'bound' => $bound, 'limit' => $limit];
        if ($this->whenAsked !== null) {
            ($this->whenAsked)();
        }
        $held = $this->lines[$person->id] ?? [];
        if ($bound->mirrored) {
            $held = array_reverse($held);
        }
        $passed = false;
        $given = [];
        foreach ($held as $line) {
            if ($bound->moment === null || ($bound->mirrored ? $line->at > $bound->moment : $line->at < $bound->moment)) {
                $given[] = $line;
            } elseif ($bound->momentIncluded && $line->at == $bound->moment) {
                if ($bound->key === null || $passed) {
                    $given[] = $line;
                }
                $passed = $passed || $line->recordId->value === $bound->key;
            }
        }

        return array_slice($given, 0, $limit);
    }
}
