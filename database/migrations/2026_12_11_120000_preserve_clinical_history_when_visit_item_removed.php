<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Financial visit editors may replace source rows. Retain clinical documentation and
        // its original source ID in audit snapshots without preventing that existing workflow.
        Schema::table('clinical_procedures', function (Blueprint $table): void {
            $table->dropForeign(['source_visit_item_id']);
            $table->foreign('source_visit_item_id')->references('id')->on('visit_treatment_cases')->nullOnDelete();
        });
    }

    public function down(): void
    {
        // Retain evidence and the non-blocking source relationship on application rollback.
    }
};
