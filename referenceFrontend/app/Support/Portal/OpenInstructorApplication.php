<?php

declare(strict_types=1);

namespace App\Support\Portal;

/**
 * One row of "Your applications" on the page of classes (docs/design.md EVT-41, POR-12): an open
 * application to teach a program, as listPersonInstructorApplications answers it, with the address that
 * withdraws it, and its id and version tag, which Withdraw sends back (App\Support\Admin\RecordTags).
 */
final readonly class OpenInstructorApplication
{
    /**
     * @param  string  $program  The program's name.
     * @param  string  $note  What the person wrote they know about it.
     * @param  string  $applied  The day they applied, in words.
     * @param  string  $withdraw  The address Withdraw sends to.
     * @param  string  $id  The application's id.
     * @param  string  $etag  The application's version tag, as the list read it.
     */
    public function __construct(
        public string $program,
        public string $note,
        public string $applied,
        public string $withdraw,
        public string $id,
        public string $etag,
    ) {}
}
