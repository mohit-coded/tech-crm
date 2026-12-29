<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Why a Message ended up 'failed', when we know it — currently only
     * set for sends we refused ourselves (Message::FAILURE_OPTED_OUT), so
     * staff can see in the conversation why a message never went out.
     */
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->string('failure_reason')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('failure_reason');
        });
    }
};
