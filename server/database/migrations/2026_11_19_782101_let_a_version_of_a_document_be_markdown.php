<?php

/*
 * A document's text is written in Markdown (docs/design.md CNT-7): a version of format `markdown` is read as
 * CommonMark. A version kept with the marks keeps them.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Let a version be of format `markdown`.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE document_versions DROP CONSTRAINT IF EXISTS document_versions_body_format_known');
        DB::statement("ALTER TABLE document_versions ADD CONSTRAINT document_versions_body_format_known CHECK (body_format IN ('markdown', 'marks', 'plain', 'pdf', 'link'))");
    }
};
