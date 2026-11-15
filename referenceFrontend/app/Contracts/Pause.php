<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * A short wait inside a request, between two reads of something the server is still finishing, such as
 * a charge a worker carries out (docs/design.md PAY-16). A test gives one that does not wait, and counts.
 */
interface Pause
{
    /**
     * Wait.
     *
     * @param  int  $milliseconds  How long, at least one.
     */
    public function for(int $milliseconds): void;
}
