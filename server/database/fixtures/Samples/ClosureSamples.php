<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\Announcements\AnnouncementWebsiteVisibility;
use App\Models\Broadcasts\Broadcast;
use App\Models\Closures\Closure;
use App\Services\Closures\ClosureRepository;
use App\Support\ActedBy;
use App\Support\Announcements\AnnouncementWriting;
use App\Support\Closures\NewClosure;
use App\Support\Refusal;
use Carbon\CarbonImmutable;

/**
 * The chapter of closures (docs/design.md EVT-27): the times the space is closed, declared at the real now
 * through the closures part by the sample admin, as an admin declares them, each with its announcement on
 * the homes and the website and nothing sent anywhere else. All three fall after the last sample session, so
 * no session is canceled or moved. A closure whose reason is there already is not declared again, so a second
 * load adds nothing.
 */
final readonly class ClosureSamples implements SampleChapter
{
    /**
     * The closures, by their reason: the days from now they start and end, and their announcement's title and body.
     *
     * @var array<string, array{0: int, 1: int, 2: string, 3: string}>
     */
    private const array CLOSURES = [
        'The building is closed for the holidays.' => [100, 102, 'Closed for the holidays', 'The space is closed for the holidays. Happy making, and see you after the break!'],
        'The shop floors are being refinished.' => [120, 123, 'Closed for floor refinishing', 'The shop floors are being sealed. Please keep out until the finish has cured.'],
        'The city inspects the new electrical panel.' => [140, 141, 'Closed for the electrical inspection', 'The power is off while the city inspects the new panel. Back the next morning.'],
    ];

    /**
     * @param  ClosureRepository  $closures  Declares each closure.
     */
    public function __construct(private ClosureRepository $closures) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'closures';
    }

    /**
     * What it holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'the times the space is closed';
    }

    /**
     * Nothing is made at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Nothing is done through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * Declare the closures not there yet.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $there = array_flip(array_map(strval(...), (new Closure)->newQuery()->whereIn('reason', array_keys(self::CLOSURES))->pluck('reason')->all()));
        $now = CarbonImmutable::instance($context->now)->utc()->startOfDay();
        $made = 0;
        foreach (self::CLOSURES as $reason => [$starts, $ends, $title, $body]) {
            if (isset($there[$reason])) {
                continue;
            }
            $announcement = new AnnouncementWriting($title, $body, null, $now->addDays($ends), AnnouncementWebsiteVisibility::Everyone, [], []);
            $declared = $this->closures->declare(new NewClosure($now->addDays($starts)->toDateTimeImmutable(), $now->addDays($ends)->toDateTimeImmutable(), $reason, $announcement, []), ActedBy::person($context->admin()), static fn (Broadcast $broadcast): ?Refusal => null);
            if ($declared instanceof Refusal) {
                throw new \LogicException("A sample was refused: {$declared->devMessage}");
            }
            $made++;
        }

        return $made;
    }
}
