<?php

namespace App\Services\Beauty;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BeautyInboundEnvelope
{
    public static function store(array $inbound): string
    {
        $id = (string) Str::uuid();
        DB::table('beauty_ai_inbound_envelopes')->insert([
            'id' => $id,
            'content' => Crypt::encryptString(json_encode($inbound, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
            'expires_at' => now()->addMinutes(30),
        ]);

        return $id;
    }

    public static function read(string $id): ?array
    {
        $content = DB::table('beauty_ai_inbound_envelopes')->where('id', $id)
            ->where('expires_at', '>', now())->value('content');

        return $content === null ? null : json_decode(Crypt::decryptString($content), true, flags: JSON_THROW_ON_ERROR);
    }

    public static function forget(string $id): void
    {
        DB::table('beauty_ai_inbound_envelopes')->where('id', $id)->delete();
    }

    public static function prune(): void
    {
        DB::table('beauty_ai_inbound_envelopes')->where('expires_at', '<=', now())->delete();
    }
}
