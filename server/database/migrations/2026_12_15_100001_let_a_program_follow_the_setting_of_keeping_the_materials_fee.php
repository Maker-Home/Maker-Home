<?php

/*
 * A program may state nothing of whether a person's cancel after the full-refund deadline keeps the
 * materials fee (docs/design.md EVT-7): `programs.keeps_materials_fee` takes null, and a program that holds
 * null follows the organization's setting `sessionKeepsMaterialsFee`. Every program there is keeps the yes or
 * no it holds, and so states its own.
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
        DB::statement('ALTER TABLE programs ALTER COLUMN keeps_materials_fee DROP NOT NULL');
        DB::statement('ALTER TABLE programs ALTER COLUMN keeps_materials_fee DROP DEFAULT');
    }
};
