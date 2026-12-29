<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Set when the contact texts an opt-out keyword (STOP etc.) to the
     * location's Twilio number, cleared by an opt-in keyword (START etc.).
     * See TwilioWebhookController. Non-null means: never send them SMS.
     */
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->timestamp('sms_opted_out_at')->nullable()->after('phone');
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn('sms_opted_out_at');
        });
    }
};
