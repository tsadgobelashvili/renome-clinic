<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('clinical_lab_associations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_main_work_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('confirmed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('confirmed_at');
        });
        Schema::create('clinical_lab_association_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_main_work_id')->constrained()->restrictOnDelete();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('previous_patient_id')->nullable();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->text('reason')->nullable();
            $table->timestamp('created_at');
        });
    }
    // Clinical identity confirmations and audits are intentionally retained.
    public function down(): void {}
};
