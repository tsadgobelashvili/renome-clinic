<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinical_options', function (Blueprint $table): void {
            $table->id();
            $table->string('category', 30);
            $table->string('name', 150);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['category', 'name']);
        });
        Schema::create('clinical_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('doctor_id')->constrained()->restrictOnDelete();
            $table->date('treatment_date');
            $table->string('direction', 30);
            $table->text('summary');
            $table->text('notes')->nullable();
            $table->text('recommendations')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->uuid('request_key')->unique();
            $table->string('payload_hash', 64);
            $table->string('content_fingerprint', 64)->unique();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['patient_id', 'treatment_date', 'id']);
            $table->index(['treatment_date', 'id']);
            $table->index(['direction', 'treatment_date']);
            $table->index(['doctor_id', 'treatment_date']);
            $table->index(['created_by', 'treatment_date']);
        });
        Schema::create('clinical_procedures', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('clinical_record_id')->constrained()->restrictOnDelete();
            $table->string('type', 40);
            $table->json('details');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->index('clinical_record_id');
        });
        Schema::create('clinical_lab_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('clinical_procedure_id')->constrained()->restrictOnDelete();
            $table->foreignId('lab_main_work_id')->constrained()->restrictOnDelete();
            $table->string('stage', 20);
            $table->unsignedInteger('quantity');
            $table->json('snapshot');
            $table->unique(['clinical_procedure_id', 'lab_main_work_id']);
            $table->index(['lab_main_work_id', 'stage']);
        });
        Schema::create('clinical_record_audits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('clinical_record_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('action', 20);
            $table->json('before')->nullable();
            $table->json('after');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['clinical_record_id', 'id']);
        });
    }

    public function down(): void
    {
        // Clinical documentation and audit evidence must survive application rollback.
    }
};
