<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_user', function (Blueprint $table): void {
            // Version 1 preserves existing role-based rules until the administrator saves access.
            $table->unsignedTinyInteger('access_version')->default(1);
            $table->string('agenda_scope', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('company_user', function (Blueprint $table): void {
            $table->dropColumn(['access_version', 'agenda_scope']);
        });
    }
};
