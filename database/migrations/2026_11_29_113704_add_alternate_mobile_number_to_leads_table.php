<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /*
     | An optional second number for the same customer. Not indexed and not
     | unique: the duplicate and repeat-enquiry checks keep matching on
     | mobile_number alone.
     */
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('alternate_mobile_number', 10)->nullable()->after('mobile_number');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('alternate_mobile_number');
        });
    }
};
