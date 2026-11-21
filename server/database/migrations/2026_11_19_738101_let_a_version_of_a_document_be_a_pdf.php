<?php

/*
 * A version of an agreement may be given as a PDF (docs/design.md AGR-1): its format is `pdf`, its body is empty,
 * and its whole is its one stored file. The check of the known formats takes `pdf`, and a version given as a PDF
 * holds no body.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Let a version be of format `pdf`, with an empty body.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE document_versions DROP CONSTRAINT IF EXISTS document_versions_body_format_known');
        DB::statement("ALTER TABLE document_versions ADD CONSTRAINT document_versions_body_format_known CHECK (body_format IN ('marks', 'plain', 'pdf'))");
        DB::statement("ALTER TABLE document_versions ADD CONSTRAINT document_versions_pdf_has_no_body CHECK (body_format <> 'pdf' OR body = '')");
    }
};
