<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lets the API count assistant questions per user or guest session per day, and log refused ones. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('guest_session_id')->nullable()->after('user_id');
            $table->string('ip', 45)->nullable()->after('guest_session_id');
            $table->boolean('out_of_scope')->default(false)->after('failed');

            $table->index(['user_id', 'created_at'], 'agent_logs_user_day');
            $table->index(['guest_session_id', 'created_at'], 'agent_logs_guest_day');
            $table->index(['ip', 'created_at'], 'agent_logs_ip_day');
        });
    }

    public function down(): void
    {
        Schema::table('agent_logs', function (Blueprint $table) {
            $table->dropIndex('agent_logs_user_day');
            $table->dropIndex('agent_logs_guest_day');
            $table->dropIndex('agent_logs_ip_day');
            $table->dropColumn(['guest_session_id', 'ip', 'out_of_scope']);
        });
    }
};
