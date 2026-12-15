<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

/**
 * A record its certifications' stewards write as well (docs/design.md CNT-7, PRM-5): a document that goes with
 * one certification or more and with no program, need not be signed and is not in the menu, such as a tool's
 * procedure, so that the people who know a tool keep it current. The permission function answers the relationship
 * `certificationSteward` for it: a caller who manages every one of those certifications reaches it.
 */
interface CertificationStewardedRecord
{
    /**
     * The certifications whose stewards write the record, read when first asked: every certification it goes
     * with, deleted ones among them, so that one which also goes with another area's certification is the
     * admins' alone. Empty where it is no such record now: it goes with none, goes with a program, must be
     * signed, is in the menu or is retired.
     *
     * @return list<object>
     */
    public function stewardCertifications(): array;
}
