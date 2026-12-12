<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\Announcements\AnnouncementWebsiteVisibility;
use App\Models\Announcements\Announcement;
use App\Models\Broadcasts\Broadcast;
use App\Services\Announcements\AnnouncementRepository;
use App\Support\ActedBy;
use App\Support\Announcements\AnnouncementWriting;
use App\Support\Refusal;
use Carbon\CarbonImmutable;

/**
 * A chapter of the sample set: announcements on the homes (docs/design.md MSG-12), each with a period set
 * from the moment the load began. One ended by its end, one retired, two current, one shown to everyone and
 * one to those signed in only, and one scheduled to start in five days. None is ticked for email, text or a
 * shared place, so none makes a broadcast and loading the samples sends nothing. Each is found by its title, so
 * a second load makes nothing.
 */
final readonly class AnnouncementSamples implements SampleChapter
{
    /**
     * The announcements, oldest start first, by title: the body, its start and its end in days from the moment
     * the load began, who sees it on the website, and whether it is retired.
     *
     * @var array<string, array{0: string, 1: int, 2: int, 3: AnnouncementWebsiteVisibility, 4: bool}>
     */
    private const array ANNOUNCEMENTS = [
        'Spring cleanup day' => ['Everyone pitches in to sort the shared shelves and sweep every shop. Pizza after.', -40, -10, AnnouncementWebsiteVisibility::SignedIn, false],
        'Holiday hours' => ["The space keeps its usual hours on holidays, with two changes:\n\n- It closes at six on the evening before one.\n- Classes on the day itself move to the next week.", -30, 30, AnnouncementWebsiteVisibility::Everyone, true],
        'Laser cutter back in service' => ['The laser cutter has a new tube and is back in service. Check out on it again if your sign-off is more than a year old.', -10, 20, AnnouncementWebsiteVisibility::SignedIn, false],
        'Wood shop closed Saturday' => ['The wood shop floor is being sealed on Saturday. It opens again on Sunday morning.', -2, 5, AnnouncementWebsiteVisibility::Everyone, false],
        'Open house next month' => ["Bring a friend to the *open house*: tours of every shop, and short talks all evening.\n\nSee the [calendar](https://example.org/calendar) for the day.", 5, 35, AnnouncementWebsiteVisibility::Everyone, false],
    ];

    /**
     * @param  AnnouncementRepository  $announcements  Posts and retires them.
     */
    public function __construct(private AnnouncementRepository $announcements) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'announcements';
    }

    /**
     * What it holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'announcements on the homes, none sent anywhere else';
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
     * Post each announcement that is not there, as the sample admin, and retire the one retired. The book
     * takes a period that has begun or passed as given.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $there = array_flip(array_map(strval(...), (new Announcement)->newQuery()->whereIn('title', array_keys(self::ANNOUNCEMENTS))->pluck('title')->all()));
        $made = 0;
        $now = CarbonImmutable::instance($context->now)->utc();
        foreach (self::ANNOUNCEMENTS as $title => [$body, $starts, $ends, $visibility, $retired]) {
            if (isset($there[$title])) {
                continue;
            }
            $writing = new AnnouncementWriting($title, $body, $now->addDays($starts), $now->addDays($ends), $visibility, [], []);
            $posted = $this->announcements->post($writing, ActedBy::person($context->admin()), static fn (Broadcast $broadcast): ?Refusal => null);
            if ($posted instanceof Refusal) {
                throw new \LogicException("A sample was refused: {$posted->devMessage}");
            }
            if ($retired) {
                $this->announcements->retire($posted);
            }
            $made++;
        }

        return $made;
    }
}
