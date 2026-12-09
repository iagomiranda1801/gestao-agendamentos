<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('beauty_ai_flows', function (Blueprint $table): void {
            $table->foreignId('company_id')->primary()->constrained()->cascadeOnDelete();
            $table->json('draft');
            $table->json('published')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
        });

        Schema::create('beauty_ai_inbound_envelopes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->text('content');
            $table->timestamp('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('beauty_ai_inbound_envelopes');
        Schema::dropIfExists('beauty_ai_flows');
    }
};
