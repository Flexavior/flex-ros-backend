<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_reopen_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('customer_client_id', 30)->nullable();
            $table->string('prior_lead_status', 30);
            $table->string('prior_lead_stage', 120)->nullable();
            $table->string('new_lead_status', 30);
            $table->string('new_lead_stage', 120)->nullable();
            $table->boolean('customer_soft_deleted')->default(false);
            $table->text('reason');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_reopen_audits');
    }
};