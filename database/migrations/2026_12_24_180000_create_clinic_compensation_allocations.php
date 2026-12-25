<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('salary_settlement_items', function (Blueprint $table) {
            // Original visit_treatment_case_id uniqueness remains intact.
            $table->foreignId('incremental_procedure_id')->nullable()->index()->constrained('visit_treatment_cases')->restrictOnDelete();
        });
        Schema::create('clinic_compensation_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('salary_settlement_item_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('procedure_id')->constrained('visit_treatment_cases')->restrictOnDelete();
            $table->foreignId('doctor_id')->constrained()->restrictOnDelete();
            $table->string('currency', 3);
            $table->date('receipt_cutoff');
            $table->bigInteger('allocated_minor');
            $table->bigInteger('counterpart_minor')->default(0);
            $table->bigInteger('cumulative_entitlement_minor');
            $table->json('policy_snapshot');
            $table->json('basis_snapshot');
            $table->char('claim_key',64)->unique();
            $table->timestamps();
            $table->index(['procedure_id','doctor_id']);
        });
    }
    public function down(): void
    {
        throw new RuntimeException('Compensation allocations are immutable financial evidence. Use a forward migration.');
    }
};
