<?php

use App\Enums\CaseEmailStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('case_email_outboxes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dental_case_id')->constrained('dental_cases')->cascadeOnDelete();
            $table->string('type', 50);
            $table->string('recipient');
            $table->string('status', 20)->default(CaseEmailStatus::Pending->value);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('available_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['dental_case_id', 'type', 'recipient'], 'case_email_outboxes_unique');
            $table->index(['status', 'available_at'], 'case_email_outboxes_status_available_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('case_email_outboxes');
    }
};
