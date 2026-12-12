<?php

namespace App\Http\Controllers;

use App\Filament\App\Pages\OperationsAssistantPage;
use App\Models\AudioUsage;
use App\Services\AI\CompanyAudioService;
use App\Services\WhatsApp\Audio\AudioTranscription;
use Filament\Facades\Filament;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Telescope\Telescope;

class TranscribeAssistantAudioController
{
    public function __invoke(Request $request, CompanyAudioService $service): JsonResponse
    {
        $company = Filament::getTenant();
        abort_unless(OperationsAssistantPage::canAccess() && $service->enabled($company, AudioUsage::ASSISTANT), 403);
        $id = (string) $request->header('X-Recording-Id');
        abort_unless(Str::isUuid($id) && $request->header('Content-Type') === 'audio/wav', 422);
        $max = min((int) config('services.whatsapp_audio.max_bytes'), $service->maxSeconds($company) * 32000 + 44);
        abort_if((int) $request->header('Content-Length') > $max, 413);
        $binary = $request->getContent();
        $length = strlen($binary);
        abort_if($length > $max, 413);

        // Only accept the recorder's mono 16 kHz, 16-bit PCM. Compute time from the actual samples.
        $expected = 'RIFF'.pack('V', $length - 8).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16)
            .'data'.pack('V', $length - 44);
        abort_unless($length > 44 && $length % 2 === 0 && str_starts_with($binary, $expected), 422);
        $seconds = (int) ceil(($length - 44) / 32000);

        $result = Telescope::withoutRecording(fn () => $service->transcribe(
            $company, AudioUsage::ASSISTANT, $request->user()->id.':'.$id, $binary, 'wav', $seconds,
        ));

        if (! $result->isOk()) {
            $message = match ($result->status) {
                AudioTranscription::LIMIT => 'Este áudio ultrapassa o saldo de minutos do mês. Envie um áudio mais curto ou digite o pedido.',
                AudioTranscription::UNAVAILABLE => 'A chave OpenRouter para áudio não está configurada. Avise o administrador.',
                AudioTranscription::DISABLED => 'O microfone foi desativado para esta empresa.',
                AudioTranscription::DUPLICATE => 'Esta gravação já foi processada.',
                default => 'Não consegui transcrever o áudio. Tente novamente ou digite o pedido.',
            };

            return response()->json(compact('message'), 422);
        }

        return response()->json(['text' => $result->text])->header('Cache-Control', 'no-store');
    }
}
