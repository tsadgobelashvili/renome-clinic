<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('clinic_expense_basis_approvals',function(Blueprint $t){
            $t->id();
            $t->foreignId('procedure_id')->constrained('visit_treatment_cases')->restrictOnDelete();
            $t->foreignId('source_item_id')->constrained('salary_settlement_items')->restrictOnDelete();
            $t->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $t->bigInteger('amount_minor');
            $t->char('evidence_hash',64)->index();
            $t->json('evidence');
            $t->text('reason');
            $t->timestamp('invalidated_at')->nullable();
            $t->json('invalidation')->nullable();
            $t->timestamps();
            $t->index(['procedure_id','invalidated_at']);
        });
    }
    public function down(): void {
        throw new RuntimeException('Approval audit evidence must be retained. Use a forward migration.');
    }
};
