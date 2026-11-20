<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\RandomSource;
use App\Enums\Blasts\BlastChannel;
use App\Models\Blasts\Blast;
use App\Models\MailingLists\MailingList;
use App\Services\Blasts\BlastBook;
use App\Support\ActedBy;
use App\Support\Blasts\BlastLongVersion;
use App\Support\Blasts\BlastWriting;
use App\Support\Notifications\SharedPlace;
use App\Support\Refusal;
use Carbon\CarbonImmutable;

/**
 * Blasts for tests (docs/codingStandards.md, Tests), made and sent through the blasts part's book as an
 * operation would, never by writing rows. Every name carries a random tail, so what one test makes never
 * meets what another made. The caller sets who is acting.
 */
final readonly class BlastFixture
{
    /** The subject every blast of the fixture carries. */
    public const string SUBJECT = 'Open house this week';

    /** The long version's body every blast of the fixture carries. */
    public const string BODY = 'Doors open at six. Bring a project.';

    /** The short version every blast of the fixture carries. */
    public const string SHORT = 'Open house at six.';

    /**
     * @param  BlastBook  $blasts  The blasts.
     * @param  RandomSource  $random  The tail of every name.
     */
    public function __construct(
        private BlastBook $blasts,
        private RandomSource $random,
    ) {}

    /**
     * A draft to some lists, written whole for every channel.
     *
     * @param  list<MailingList>  $lists  Its lists.
     * @param  list<BlastChannel>  $channels  Its channels.
     * @param  list<SharedPlace>  $places  Its shared places.
     *
     * @throws \LogicException When it is refused, as for a list retired.
     */
    public function draft(array $lists, array $channels = [BlastChannel::Email], array $places = []): Blast
    {
        $blast = $this->blasts->create(new BlastWriting(
            'Sample blast '.bin2hex($this->random->bytes(4)),
            new BlastLongVersion(self::SUBJECT, self::BODY),
            self::SHORT,
            $channels,
            array_map(static fn (MailingList $list): string => $list->public_id, $lists),
            $places,
        ), ActedBy::system());
        if ($blast instanceof Refusal) {
            throw new \LogicException('A sample blast was refused: '.$blast->devMessage);
        }

        return $blast;
    }

    /**
     * A blast whose send is ordered for a moment, through the book alone, as the operation orders it once
     * it judged the blast.
     *
     * @param  Blast  $blast  The blast.
     * @param  CarbonImmutable  $sendAt  When.
     *
     * @throws \LogicException When it is refused, as once its send started.
     */
    public function ordered(Blast $blast, CarbonImmutable $sendAt): Blast
    {
        $ordered = $this->blasts->orderSend($blast, $sendAt, ActedBy::system(), static fn (Blast $locked): ?Refusal => null);
        if ($ordered instanceof Refusal) {
            throw new \LogicException('A sample send was refused: '.$ordered->devMessage);
        }

        return $ordered;
    }
}
