<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\RandomSource;
use App\Contracts\SettingsReader;
use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Models\Programs\Program;
use App\Services\Programs\Programs;
use App\Support\Memberships\Money;
use App\Support\Programs\NewProgram;
use App\Support\Refusal;
use App\Support\Sessions\PricingLevelInput;
use App\Support\System\SystemSettings;

/**
 * Programs for tests and samples (docs/codingStandards.md, Tests), built through the programs part's
 * service as an operation would build them, never by writing rows, and shaped like the classes run today:
 * a class for members with a member's price alone, often free, and a few seats; and a class with a
 * member's price, a nonmember's price and a materials fee.
 *
 * Every name is a placeholder with a random tail, so what one test makes never meets what another made.
 * Every price is in the organization's currency as the settings hold it; the caller sets who is acting.
 */
final readonly class ProgramFixture
{
    /**
     * @param  Programs  $programs  The programs.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  RandomSource  $random  The tail of every name.
     */
    public function __construct(
        private Programs $programs,
        private SettingsReader $settings,
        private RandomSource $random,
    ) {}

    /**
     * A class for members: for members, a member's price alone, free unless one is given, no nonmember's
     * price and no materials fee, a few seats, two hours, and closed to the youngest band.
     *
     * @param  int  $seats  Its seats: three to eight, as today.
     * @param  int  $memberPrice  The member's price, in minor units: zero is free.
     * @param  string  $stem  The start of its name, which ends in a tail of its own.
     */
    public function forMembers(int $seats = 6, int $memberPrice = 0, string $stem = 'Safety class one'): Program
    {
        return $this->program(new NewProgram(
            $stem.' '.$this->tail(),
            "How to use the sample machine safely.\nBring closed shoes.",
            [new PricingLevelInput(null, null, null, $this->money($memberPrice), null, null, null)],
            7200,
            $seats,
            [['fromAge' => 0, 'line' => AgeLine::NotAtAll]],
            ProgramType::ClassProgram,
            ProgramAudience::Members,
        ));
    }

    /**
     * A class with two prices and a materials fee, for everyone: a member's price, a higher nonmember's
     * price and the fee for what each person takes home.
     *
     * @param  int  $memberPrice  The member's price, in minor units.
     * @param  int  $nonmemberPrice  The nonmember's price, in minor units.
     * @param  int  $materialsFee  The materials fee, in minor units.
     * @param  int  $seats  Its seats.
     */
    public function withTwoPrices(int $memberPrice = 2000, int $nonmemberPrice = 3500, int $materialsFee = 1500, int $seats = 12): Program
    {
        return $this->program(new NewProgram(
            'Make and take class '.$this->tail(),
            'Make a sample piece and take it home.',
            [new PricingLevelInput(null, null, null, $this->money($memberPrice), $this->money($nonmemberPrice), $this->money($materialsFee), null)],
            10800,
            $seats,
            [],
            ProgramType::ClassProgram,
        ));
    }

    /**
     * A class with several pricing levels, for everyone, each with its own prices and materials fee, in the
     * order given (EVT-43).
     *
     * @param  list<array{0: string, 1: int, 2: int, 3: int, 4?: ?int}>  $levels  Each level's name, member's price, nonmember's price and materials fee, in minor units, and its number, where it has one.
     * @param  int  $seats  Its seats, where no level has a number: one with a number limits its seats by its levels alone.
     */
    public function withLevels(array $levels, int $seats = 12): Program
    {
        return $this->program(new NewProgram(
            'Kit class '.$this->tail(),
            'Build a sample kit and take it home.',
            array_map(fn (array $level): PricingLevelInput => new PricingLevelInput(null, $level[0], null, $this->money($level[1]), $this->money($level[2]), $this->money($level[3]), $level[4] ?? null), $levels),
            10800,
            array_filter($levels, static fn (array $level): bool => ($level[4] ?? null) !== null) === [] ? $seats : null,
            [],
            ProgramType::ClassProgram,
        ));
    }

    /**
     * A program of the facts given.
     *
     * @param  NewProgram  $program  Its facts.
     *
     * @throws \LogicException When the programs refuse it.
     */
    public function program(NewProgram $program): Program
    {
        $made = $this->programs->create($program);
        if ($made instanceof Refusal) {
            throw new \LogicException("The fixture was refused: {$made->code->value}, {$made->devMessage}");
        }

        return $made;
    }

    /**
     * An amount in the organization's currency.
     *
     * @param  int  $amount  The minor units.
     */
    private function money(int $amount): Money
    {
        return new Money($amount, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY));
    }

    /**
     * A random tail for a name.
     */
    private function tail(): string
    {
        return bin2hex($this->random->bytes(4));
    }
}
