<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinical_procedures', function (Blueprint $table): void {
            $table->string('direction', 30)->nullable()->index();
            $table->foreignId('source_visit_item_id')->nullable()->unique()->constrained('visit_treatment_cases')->restrictOnDelete();
        });
        // Retain locally recorded values and original audit evidence. No financial source is written.
        DB::table('clinical_procedures')->update(['direction' => DB::raw('(SELECT direction FROM clinical_records WHERE clinical_records.id = clinical_procedures.clinical_record_id)')]);
    }

    public function down(): void
    {
        // Preserve clinical documentation, source reconciliation and audit evidence on app rollback.
    }
};
