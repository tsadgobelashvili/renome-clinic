<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void { Schema::create('clinical_user_access',function(Blueprint $t){$t->id();$t->foreignId('user_id')->unique()->constrained()->restrictOnDelete();$t->foreignId('doctor_id')->nullable()->unique()->constrained()->restrictOnDelete();$t->foreignId('employee_id')->nullable()->unique()->constrained()->restrictOnDelete();$t->boolean('enabled')->default(false);$t->unsignedInteger('session_version')->default(1);$t->timestamps();}); }
 public function down(): void { /* Retain account links and revocation versions on application rollback. */ }
};
