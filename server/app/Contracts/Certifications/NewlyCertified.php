<?php

declare(strict_types=1);

namespace App\Contracts\Certifications;

/**
 * What follows a person newly holding a certification (docs/design.md CERT-11, CERT-12), as the programs
 * part answers it to the certifications part: where a program names the certification for its teachers,
 * the person is made one of its active instructors, in the same transaction that makes the holding and
 * through the audit path. It is asked for a grant that is not a renewal and for a holding an import makes,
 * never for a renewal, so a person an admin marked not active stays so when their holding is renewed.
 */
interface NewlyCertified
{
    /**
     * Make the person active for the program that names the certification for its teachers, where they
     * are not already.
     *
     * @param  int  $certificationKey  The certification's row key.
     * @param  int  $personKey  The person's row key.
     */
    public function handleCertified(int $certificationKey, int $personKey): void;
}
