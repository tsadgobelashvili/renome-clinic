<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashbox_closing_audits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cashbox_day_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('action', 40);
            $table->string('subject', 160)->nullable();
            $table->text('reason');
            $table->json('before_values')->nullable();
            $table->json('after_values')->nullable();
            $table->timestamp('created_at');
            $table->index(['cashbox_day_id', 'id']);
        });
    }

    public function down(): void
    {
        if (DB::table('cashbox_closing_audits')->exists()) {
            throw new RuntimeException('Cash closing audit evidence must not be discarded. Disable automation instead.');
        }
        Schema::dropIfExists('cashbox_closing_audits');
    }
};
