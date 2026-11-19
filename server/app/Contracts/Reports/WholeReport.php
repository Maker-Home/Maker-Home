<?php

declare(strict_types=1);

namespace App\Contracts\Reports;

/**
 * A report whose rows are about no one person and yet tell what its permission shows of everyone, as
 * what each class took in and what its instructors earned (docs/design.md REP-7, INS-8). A row about
 * nobody is given to every caller who may run its report, so such a report is run, read and sent only for
 * a caller who holds its permission for every record: one who holds it only through a relationship to
 * some people, as a person holds it for their own records, is refused.
 */
interface WholeReport extends ReportDefinition {}
