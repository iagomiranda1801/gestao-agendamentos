<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->boolean('available_for_beauty_ai')->default(false);
            $table->index(['company_id', 'available_for_beauty_ai', 'is_active'], 'products_beauty_ai_catalog_index');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropIndex('products_beauty_ai_catalog_index');
            $table->dropColumn('available_for_beauty_ai');
        });
    }
};
