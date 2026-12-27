<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Certification;
use App\ApiClient\Program;

/**
 * The programs and the certifications that carry a document (CNT-7), every one, as each list kept to the
 * document gives them: what a caller may not list is none.
 */
final readonly class DocumentCarriers
{
    /**
     * @param  list<Program>  $programs  The programs that carry it, not retired, by name.
     * @param  list<Certification>  $certifications  The certifications that carry it, not deleted, in the list's order.
     */
    public function __construct(
        public array $programs,
        public array $certifications,
    ) {}
}
