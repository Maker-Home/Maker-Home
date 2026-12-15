<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * One instructor's share of a session's pay, as in force (docs/design.md INS-3): the person by id and name,
 * and nothing else of them, as a session's page names its instructors to everyone who may read the session,
 * with their whole percent.
 */
#[Example(['personId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'name' => 'Example Person', 'percent' => 50])]
final readonly class PayShare
{
    /**
     * @param  PublicId  $personId  The instructor's id.
     * @param  string  $name  Their name.
     * @param  int  $percent  Their whole percent, 0 to 100; a session's shares total 100.
     */
    public function __construct(
        public PublicId $personId,
        public string $name,
        public int $percent,
    ) {}
}
