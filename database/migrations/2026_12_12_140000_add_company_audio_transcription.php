<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->string('audio_key_source', 16)->default('company');
            $table->text('audio_api_key')->nullable();
            $table->string('audio_model', 120)->nullable();
            $table->unsignedInteger('audio_max_seconds')->default(180);
            $table->unsignedInteger('audio_monthly_minutes')->default(300);
            $table->boolean('audio_whatsapp')->default(true);
            $table->boolean('audio_assistant')->default(true);
            $table->boolean('audio_alerts')->default(true);
        });

        Schema::table('assistance_bot_messages', fn (Blueprint $table) => $table->unsignedInteger('audio_seconds')->nullable());

        Schema::create('audio_usages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->char('request_hash', 64);
            $table->string('channel', 16);
            $table->string('key_source', 16);
            $table->string('model', 120);
            $table->date('local_date');
            $table->unsignedInteger('seconds');
            $table->string('status', 16);
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->decimal('cost_usd', 20, 12)->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'request_hash']);
            $table->index(['company_id', 'local_date', 'status']);
            $table->index('local_date');
        });
    }

    public function down(): void
    {
        DB::table('companies')->whereJsonContains('enabled_modules', 'audio_transcription')
            ->chunkById(100, function ($companies): void {
                foreach ($companies as $company) {
                    $modules = json_decode($company->enabled_modules, true, flags: JSON_THROW_ON_ERROR);
                    DB::table('companies')->where('id', $company->id)->update([
                        'enabled_modules' => json_encode(array_values(array_diff($modules, ['audio_transcription']))),
                    ]);
                }
            });
        Schema::dropIfExists('audio_usages');
        Schema::table('assistance_bot_messages', fn (Blueprint $table) => $table->dropColumn('audio_seconds'));
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn([
            'audio_key_source', 'audio_api_key', 'audio_model', 'audio_max_seconds',
            'audio_monthly_minutes', 'audio_whatsapp', 'audio_assistant', 'audio_alerts',
        ]));
    }
};
