<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AudioUsage extends Model
{
    public const WHATSAPP = 'whatsapp';

    public const ASSISTANT = 'assistant';

    public const CHANNELS = [
        self::WHATSAPP => 'WhatsApp',
        self::ASSISTANT => 'Assistente IA',
    ];

    protected $guarded = ['id'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
