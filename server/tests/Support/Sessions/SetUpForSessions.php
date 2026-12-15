<?php

declare(strict_types=1);

namespace Tests\Support\Sessions;

use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\Programs\Program;
use App\Services\Programs\Programs;
use App\Support\Memberships\Money;
use App\Support\Programs\ProgramChange;
use App\Support\Refusal;
use App\Support\Sessions\AreaDetails;
use App\Support\Sessions\CategoryDetails;
use App\Support\Sessions\PricingLevelInput;
use App\Support\Sessions\ProgramDetails;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\CategoryFixture;
use Database\Fixtures\ProgramFixture;
use Database\Fixtures\SignedAgreementFixture;

/**
 * The one way the events part's tests make the areas, categories and programs sessions name (section 3.3 of
 * the sessions plan): those are other parts' records, so this stands between the tests and those parts, and
 * makes each through that part's own fixture and service, as an operation would. Every name has a random
 * tail, so a test reads a name from the facts it was given and never types one.
 *
 * A test whose sessions ask agreements takes a copy that lists them ({@see listing()}): every area it makes sits
 * inside an area of the copy's own that lists them, so a session held there asks them (docs/design.md ACC-30,
 * AGR-4), and {@see relist()} changes what they all ask at once. That area sits inside one at the top that
 * lists nothing, so what the areas at the top list, which a session held elsewhere asks, does not grow with them.
 * A plain copy is made of nothing of the agreements part, which is handed in only to {@see listing()}: making
 * one builds none of the services a test swaps out after its base's setUp (the store of files reads the
 * plugins, and keeps those of the folders read when it was made).
 */
final readonly class SetUpForSessions
{
    /**
     * @param  AreaFixture  $areas  The areas.
     * @param  CategoryFixture  $categories  The categories.
     * @param  ProgramFixture  $programFixture  The programs' shapes.
     * @param  Programs  $programs  The programs part, which answers a program's facts and changes one.
     * @param  ?SignedAgreementFixture  $signedAgreements  Lists agreements on an area; null for a plain copy.
     * @param  ?AreaDetails  $inside  The area that lists the agreements, which every area made sits inside; null for a plain copy.
     */
    public function __construct(
        private AreaFixture $areas,
        private CategoryFixture $categories,
        private ProgramFixture $programFixture,
        private Programs $programs,
        private ?SignedAgreementFixture $signedAgreements = null,
        private ?AreaDetails $inside = null,
    ) {}

    /**
     * A copy every area of which asks some agreements, in order: each is made inside one area that lists them,
     * which sits inside one at the top that lists nothing.
     *
     * @param  SignedAgreementFixture  $signedAgreements  Lists the agreements on the area.
     * @param  Document  ...$agreements  The agreements, each signed and not retired.
     */
    public function listing(SignedAgreementFixture $signedAgreements, Document ...$agreements): self
    {
        $copy = new self($this->areas, $this->categories, $this->programFixture, $this->programs, $signedAgreements, $this->areas->area('Building', $this->areas->area('Site')));
        $copy->relist(...$agreements);

        return $copy;
    }

    /**
     * Change what every area of a copy that lists agreements asks from now on, in order, in place of what it
     * asked.
     *
     * @param  Document  ...$agreements  The agreements, each signed and not retired; none to ask none.
     *
     * @throws \LogicException For a plain copy.
     */
    public function relist(Document ...$agreements): void
    {
        $inside = $this->inside ?? throw new \LogicException('A plain copy lists no agreements.');
        $signedAgreements = $this->signedAgreements ?? throw new \LogicException('A plain copy lists no agreements.');
        $signedAgreements->requireOn((new Area)->newQuery()->whereKey($inside->key)->firstOrFail(), ...$agreements);
    }

    /**
     * An area, inside the area that lists the agreements of a copy that lists some.
     *
     * @param  string  $name  The start of its name.
     * @param  bool  $retired  Whether it is retired.
     */
    public function area(string $name = 'Area one', bool $retired = false): AreaDetails
    {
        if ($this->inside === null) {
            return $retired ? $this->areas->retiredArea($name) : $this->areas->area($name);
        }
        $area = $this->areas->area($name, $this->inside);

        return $retired ? $this->areas->retire($area) : $area;
    }

    /**
     * A category.
     *
     * @param  string  $name  The start of its name.
     * @param  bool  $retired  Whether it is retired.
     */
    public function category(string $name = 'Sample category', bool $retired = false): CategoryDetails
    {
        return $retired ? $this->categories->retiredCategory($name) : $this->categories->category($name);
    }

    /**
     * A program for members that gives a sign-off: a member's price alone, two hours and few seats, and
     * closed to the youngest band.
     *
     * @param  Money  $memberPrice  The member's price, zero where it is free.
     * @param  int  $seats  Its seats.
     * @param  bool  $retired  Whether it is retired.
     */
    public function membersProgram(Money $memberPrice, int $seats = 6, bool $retired = false): ProgramDetails
    {
        $program = $this->programFixture->forMembers($seats, $memberPrice->amount);
        if ($retired) {
            $this->programs->retire($program);
        }

        return $this->getDetails($program);
    }

    /**
     * A program with two prices and a materials fee, three hours and twelve seats.
     *
     * @param  Money  $memberPrice  The member's price.
     * @param  Money  $nonmemberPrice  The nonmember's price.
     * @param  Money  $materialsFee  The materials fee.
     */
    public function twoPriceProgram(Money $memberPrice, Money $nonmemberPrice, Money $materialsFee): ProgramDetails
    {
        return $this->getDetails($this->programFixture->withTwoPrices($memberPrice->amount, $nonmemberPrice->amount, $materialsFee->amount));
    }

    /**
     * A program changed after classes of it were made: its description, its member's price and its seats,
     * through the programs part.
     *
     * @param  ProgramDetails  $program  The program.
     * @param  string  $description  Its new description.
     * @param  ?Money  $memberPrice  Its new member's price.
     * @param  ?int  $seats  Its new seats.
     *
     * @throws \LogicException When the program is not on record, or the change is refused.
     */
    public function changeProgram(ProgramDetails $program, string $description, ?Money $memberPrice, ?int $seats): ProgramDetails
    {
        $record = $this->programs->record($program->id) ?? throw new \LogicException('The sample program is not on record.');
        $first = $program->pricingLevels[0];
        $changed = $this->programs->change($record, new ProgramChange(null, $description, [new PricingLevelInput($first->id, $first->name, $first->description, $memberPrice, $first->nonmemberPrice, $first->materialsFee, $first->limit)], false, null, true, $seats, null));
        if ($changed instanceof Refusal) {
            throw new \LogicException("The change was refused: {$changed->code->value}, {$changed->devMessage}");
        }

        return $this->getDetails($changed);
    }

    /**
     * A program's facts, as the events part reads them.
     *
     * @param  Program  $program  The program.
     *
     * @throws \LogicException When the program is not on record.
     */
    private function getDetails(Program $program): ProgramDetails
    {
        return $this->programs->find($program->public_id) ?? throw new \LogicException('The sample program is not on record.');
    }
}
