<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salary_rounding_closures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('salary_settlement_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('salary_payout_id')->nullable()->constrained()->restrictOnDelete();
            $table->decimal('original_outstanding_gel', 20, 2);
            $table->decimal('adjustment_gel', 20, 2);
            $table->text('reason');
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at');
        });
    }

    public function down(): void
    { /* Retain immutable financial approval evidence. */
    }
};
