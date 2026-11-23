<?php

/*
 * A document may be a link (docs/design.md CNT-7): a version of format `link` is a title and a web address,
 * `document_versions.link_address`, with an empty body. The address is kept exactly where the format is `link`.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the address, and let a version be of format `link`.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE document_versions ADD COLUMN link_address text');
        DB::statement('ALTER TABLE document_versions DROP CONSTRAINT IF EXISTS document_versions_body_format_known');
        DB::statement("ALTER TABLE document_versions ADD CONSTRAINT document_versions_body_format_known CHECK (body_format IN ('marks', 'plain', 'pdf', 'link'))");
        DB::statement("ALTER TABLE document_versions ADD CONSTRAINT document_versions_link_has_address CHECK ((body_format = 'link') = (link_address IS NOT NULL))");
        DB::statement("ALTER TABLE document_versions ADD CONSTRAINT document_versions_link_has_no_body CHECK (body_format <> 'link' OR body = '')");
    }
};
