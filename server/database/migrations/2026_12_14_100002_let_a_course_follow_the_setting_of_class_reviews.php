<?php

/*
 * A course may state nothing of whether its classes ask their attendees for a review (docs/design.md EVT-47):
 * `courses.class_reviews_asked` takes null, and a course that holds null follows the organization's setting
 * `classReviewsAsked`. Every course there is keeps the yes or no it holds, and so states its own.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Let the column take null.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE courses ALTER COLUMN class_reviews_asked DROP NOT NULL');
    }
};
