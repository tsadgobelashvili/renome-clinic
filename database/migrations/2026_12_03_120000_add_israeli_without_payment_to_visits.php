<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('visits', 'israeli_without_payment')) {
            Schema::table('visits', fn (Blueprint $table) => $table->boolean('israeli_without_payment')->default(false));
        }
    }

    public function down(): void
    {
        // Retain the historical mode: dropping it would recreate debt for these visits.
    }
};
