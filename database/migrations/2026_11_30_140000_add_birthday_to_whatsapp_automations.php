<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_automations', function (Blueprint $table): void {
            $table->string('coupon_text', 500)->nullable()->after('message_template');
        });

        Schema::table('whatsapp_automation_sends', function (Blueprint $table): void {
            $table->unsignedSmallInteger('birthday_year')->nullable()->after('reminder_hours');
            $table->unique(
                ['whatsapp_automation_id', 'client_id', 'birthday_year'],
                'wa_auto_sends_birthday_year_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_automation_sends', function (Blueprint $table): void {
            $table->dropUnique('wa_auto_sends_birthday_year_unique');
            $table->dropColumn('birthday_year');
        });

        Schema::table('whatsapp_automations', function (Blueprint $table): void {
            $table->dropColumn('coupon_text');
        });
    }
};
