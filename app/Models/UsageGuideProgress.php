<?php

namespace App\Models;

use App\Filament\App\Support\UsageGuide;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;

class UsageGuideProgress extends Model
{
    protected $table = 'usage_guide_progress';

    public $timestamps = false;

    public static function start(UsageGuide $guide): void
    {
        static::query()->upsert([self::entry($guide)], ['company_id', 'user_id', 'guide'], ['started_at']);
    }

    public static function complete(UsageGuide $guide): void
    {
        static::query()->upsert([
            self::entry($guide) + ['completed_at' => now()],
        ], ['company_id', 'user_id', 'guide'], ['completed_at']);
    }

    private static function entry(UsageGuide $guide): array
    {
        return [
            'company_id' => Filament::getTenant()->getKey(),
            'user_id' => auth()->id(),
            'guide' => $guide->value,
            'started_at' => now(),
        ];
    }
}
