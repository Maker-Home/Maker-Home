<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The class a line of earnings is for (docs/design.md INS-4): its id and its title, a class's from its
 * course.
 */
#[Example(['id' => 'Ev7mZx2NvR9tLb4WpY8sHd', 'title' => 'Laser cutter basics'])]
final readonly class EarningClass
{
    /**
     * @param  PublicId  $id  The class's id.
     * @param  string  $title  What it is called.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
    ) {}
}
