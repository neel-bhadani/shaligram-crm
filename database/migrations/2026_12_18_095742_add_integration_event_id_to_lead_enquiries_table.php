<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /*
     | The activity-log row a repeat enquiry was recorded from. Unique, so
     | `enquiries:backfill` can never write a second row for one event; null
     | for a row with no such event.
     */
    public function up(): void
    {
        Schema::table('lead_enquiries', function (Blueprint $table) {
            $table->foreignId('integration_event_id')->nullable()->after('lead_id')
                ->unique()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('lead_enquiries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('integration_event_id');
        });
    }
};
