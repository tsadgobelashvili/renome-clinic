<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', fn (Blueprint $table) => $table->boolean('show_in_clinical_doctor_list')->default(false));
        Schema::table('clinical_records', function (Blueprint $table): void {
            $table->unsignedBigInteger('doctor_id')->nullable()->change();
            $table->foreignId('treating_employee_id')->nullable()->constrained('employees')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('clinical_records')->whereNotNull('treating_employee_id')->exists()) {
            throw new RuntimeException('Cannot remove employee treating identities while clinical history references them.');
        }
        Schema::table('clinical_records', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('treating_employee_id');
            $table->unsignedBigInteger('doctor_id')->nullable(false)->change();
        });
        Schema::table('employees', fn (Blueprint $table) => $table->dropColumn('show_in_clinical_doctor_list'));
    }
};
