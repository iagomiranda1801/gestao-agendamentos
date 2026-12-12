<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usage_guide_progress', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('guide', 64);
            $table->timestamp('started_at');
            $table->timestamp('completed_at')->nullable();
            $table->unique(['company_id', 'user_id', 'guide']);
        });

        // Only existing subscribers inherit guides. Future grants are independent.
        $this->updateModules(true);
    }

    public function down(): void
    {
        $this->updateModules(false);
        Schema::dropIfExists('usage_guide_progress');
    }

    private function updateModules(bool $grant): void
    {
        DB::table('companies')->select('id', 'enabled_modules')
            ->whereJsonContains('enabled_modules', $grant ? 'ai_assistant' : 'usage_guides')
            ->chunkById(200, function ($companies) use ($grant): void {
                foreach ($companies as $company) {
                    $modules = json_decode($company->enabled_modules, true, flags: JSON_THROW_ON_ERROR);
                    $modules = array_values(array_diff($modules, ['usage_guides']));
                    if ($grant) {
                        $modules[] = 'usage_guides';
                    }

                    DB::table('companies')->where('id', $company->id)
                        ->update(['enabled_modules' => json_encode($modules, JSON_THROW_ON_ERROR)]);
                }
            });
    }
};
