<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Two indexes for the to-do queries every big page runs.
     *
     *   todos (status, scheduled_at)  the pending buckets — overdue, due today,
     *                                 upcoming — and their lists, on the To-do
     *                                 page, the dashboard and the calendar. The
     *                                 existing (assigned_to, status,
     *                                 scheduled_at) only serves one person's
     *                                 rows, not an admin's.
     *
     *   leads (deleted_at)            Todo::hasLead() is an EXISTS on leads
     *                                 with `deleted_at is null`. Without this,
     *                                 MySQL answers it by scanning every lead
     *                                 first; with it, the to-do index above
     *                                 drives the query and leads is a primary
     *                                 key lookup.
     *
     * Adding an index is an in-place, non-locking change on MySQL 8, and
     * neither changes what any query returns.
     */
    public function up(): void
    {
        Schema::table('todos', function (Blueprint $table) {
            $table->index(['status', 'scheduled_at']);
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->index('deleted_at');
        });
    }

    public function down(): void
    {
        Schema::table('todos', function (Blueprint $table) {
            $table->dropIndex(['status', 'scheduled_at']);
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['deleted_at']);
        });
    }
};
