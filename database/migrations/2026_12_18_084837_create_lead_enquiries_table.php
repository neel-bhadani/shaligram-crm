<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /*
     | One row per repeat enquiry: a number that is already a lead, arriving
     | again from Facebook or WhatsApp. Open until somebody logs a follow-up
     | on the lead after it arrived — see LeadEnquiry::scopeOpen().
     */
    public function up(): void
    {
        Schema::create('lead_enquiries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->string('source');
            // the project the enquiry came for, which may not be the lead's own
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            // the form or campaign it came through, when the platform names one
            $table->string('form_name')->nullable();
            $table->dateTime('enquired_at');
            $table->boolean('reopened')->default(false);
            $table->dateTime('handled_at')->nullable();
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['handled_at', 'enquired_at']);
            $table->index('lead_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_enquiries');
    }
};
