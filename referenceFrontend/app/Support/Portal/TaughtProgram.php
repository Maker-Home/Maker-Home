<?php

declare(strict_types=1);

namespace App\Support\Portal;

/**
 * One row of "Programs you teach" on the page of classes (docs/design.md CERT-11, POR-12): a program whose
 * list of instructors the person is on, whether they are active for it, the address that marks them
 * active or not, and Edit the program, the page of its description and picture, with whether the program
 * answers that they are on its list of instructors, so they may use it; and the person's open offers to
 * teach it, each with Withdraw (EVT-18).
 */
final readonly class TaughtProgram
{
    /**
     * @param  string  $name  The program's name.
     * @param  bool  $active  Whether the person is active for it.
     * @param  string  $change  The address Pause my teaching and Resume my teaching send to.
     * @param  string  $edit  The address of Edit the program.
     * @param  bool  $editable  Whether the program answers that the person is on its list of instructors.
     * @param  string  $page  The address of the program's page, where its instructors read its reviews.
     * @param  list<OpenTeachingOffer>  $offers  The person's open offers to teach it, for the program or a class of it.
     */
    public function __construct(
        public string $name,
        public bool $active,
        public string $change,
        public string $edit,
        public bool $editable,
        public string $page,
        public array $offers = [],
    ) {}
}
