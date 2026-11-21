<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Models\Announcements\Announcement;
use App\Models\Blasts\Blast;
use App\Services\Announcements\AnnouncementBook;
use App\Support\ActedBy;
use App\Support\Announcements\AnnouncementWriting;
use App\Support\Refusal;

/**
 * A chapter of the sample set: announcements on the homes (docs/design.md MSG-12). Three current, two of
 * them on the website too, and one retired. None is ticked for email, text or a shared place, so none makes
 * a blast and loading the samples sends nothing. Each is found by its title, so a second load makes nothing.
 */
final readonly class AnnouncementSamples implements SampleChapter
{
    /**
     * The announcements, oldest first, by title: the body, whether the website shows it, and whether it is
     * retired.
     *
     * @var array<string, array{0: string, 1: bool, 2: bool}>
     */
    private const array ANNOUNCEMENTS = [
        'Holiday hours' => ["The space keeps its usual hours on holidays, with two changes:\n\n- It closes at six on the evening before one.\n- Classes on the day itself move to the next week.", true, true],
        'Laser cutter back in service' => ['The laser cutter has a new tube and is back in service. Check out on it again if your sign-off is more than a year old.', false, false],
        'Open house next month' => ["Bring a friend to the *open house*: tours of every shop, and short demonstrations all evening.\n\nSee the [calendar](https://example.org/calendar) for the day.", true, false],
        'Wood shop closed Saturday' => ['The wood shop floor is being sealed on Saturday. It opens again on Sunday morning.', true, false],
    ];

    /**
     * @param  AnnouncementBook  $announcements  Posts and retires them.
     */
    public function __construct(private AnnouncementBook $announcements) {}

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
     * Post each announcement that is not there, as the sample admin, and retire the one retired.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $there = array_flip(array_map(strval(...), (new Announcement)->newQuery()->whereIn('title', array_keys(self::ANNOUNCEMENTS))->pluck('title')->all()));
        $made = 0;
        foreach (self::ANNOUNCEMENTS as $title => [$body, $onWebsite, $retired]) {
            if (isset($there[$title])) {
                continue;
            }
            $posted = $this->announcements->post(new AnnouncementWriting($title, $body, $onWebsite, [], []), ActedBy::person($context->admin()), static fn (Blast $blast): ?Refusal => null);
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
