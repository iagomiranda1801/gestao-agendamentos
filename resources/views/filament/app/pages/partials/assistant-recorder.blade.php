@php
    $endpoint = route('filament.'.filament()->getCurrentPanel()->getId().'.assistant.audio', ['tenant' => filament()->getTenant()]);
    $limit = app(\App\Services\AI\CompanyAudioService::class)->maxSeconds(filament()->getTenant());
@endphp

<div
    wire:ignore
    data-url="{{ $endpoint }}"
    data-limit="{{ $limit }}"
    class="space-y-2"
    x-data="{
        state: 'idle', elapsed: 0, message: '', recorder: null, stream: null, timer: null, cancelled: false,
        init() {
            this.limit = Number(this.$el.dataset.limit);
            this.url = this.$el.dataset.url;
            this.$watch('state', value => this.$dispatch('audio-busy', value !== 'idle'));
        },
        release() {
            clearInterval(this.timer);
            this.stream?.getTracks().forEach(track => track.stop());
            this.stream = null;
        },
        destroy() {
            this.cancelled = true;
            this.release();
        },
        async start() {
            if (this.state !== 'idle') return;
            if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia || !window.MediaRecorder || !window.OfflineAudioContext) {
                this.message = 'O microfone precisa de HTTPS ou localhost e de um navegador compatível. Você pode digitar o pedido.';
                return;
            }
            this.state = 'waiting';
            this.cancelled = false;
            this.message = '';
            this.elapsed = 0;
            try {
                this.stream = await navigator.mediaDevices.getUserMedia({audio: true});
                if (this.cancelled) { this.release(); return; }
                const chunks = [];
                const recorder = new MediaRecorder(this.stream);
                this.recorder = recorder;
                recorder.ondataavailable = event => { if (event.data.size) chunks.push(event.data); };
                recorder.onstop = () => {
                    this.release();
                    if (this.cancelled) { this.state = 'idle'; return; }
                    this.send(new Blob(chunks, {type: recorder.mimeType}));
                };
                recorder.onerror = () => {
                    this.cancelled = true;
                    this.release();
                    this.state = 'idle';
                    this.message = 'Gravação interrompida. Tente novamente.';
                };
                recorder.start();
                this.state = 'recording';
                const started = Date.now();
                this.timer = setInterval(() => {
                    this.elapsed = Math.floor((Date.now() - started) / 1000);
                    if (this.elapsed >= this.limit) this.stop(false);
                }, 250);
            } catch {
                this.release();
                this.state = 'idle';
                this.message = 'Não foi possível abrir o microfone. Confira a permissão no navegador.';
            }
        },
        stop(cancel) {
            if (this.state !== 'recording') return;
            this.cancelled = cancel;
            this.state = 'sending';
            clearInterval(this.timer);
            if (this.recorder.state !== 'inactive') this.recorder.stop();
        },
        async wav(blob) {
            const limit = this.limit;
            const decoded = await new OfflineAudioContext(1, 1, 16000).decodeAudioData(await blob.arrayBuffer());
            const context = new OfflineAudioContext(1, Math.min(limit * 16000, decoded.length), 16000);
            const source = context.createBufferSource();
            source.buffer = decoded;
            source.connect(context.destination);
            source.start();
            const pcm = (await context.startRendering()).getChannelData(0);
            const data = new DataView(new ArrayBuffer(44 + pcm.length * 2));
            const tag = (at, text) => Array.from(text).forEach((c,i) => data.setUint8(at+i,c.charCodeAt(0)));
            tag(0,'RIFF'); tag(8,'WAVEfmt '); tag(36,'data');
            [[4,data.byteLength-8],[16,16],[24,16000],[28,32000],[40,data.byteLength-44]]
                .forEach(([at,n]) => data.setUint32(at,n,true));
            [[20,1],[22,1],[32,2],[34,16]].forEach(([at,n]) => data.setUint16(at,n,true));
            pcm.forEach((n,i) => data.setInt16(44+i*2, Math.max(-1,Math.min(1,n))*32767, true));
            return data.buffer;
        },
        async send(blob) {
            try {
                const body = await this.wav(blob);
                if (this.cancelled) return;
                const response = await fetch(this.url, {
                    method: 'POST', body,
                    headers: {
                        Accept: 'application/json', 'Content-Type': 'audio/wav',
                        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
                        'X-Recording-Id': crypto.randomUUID()
                    }
                });
                const result = await response.json();
                if (!response.ok) {
                    this.message = response.status === 422 && result.message ? result.message : 'Não foi possível transcrever. Confira o acesso ou tente novamente.';
                    return;
                }
                const value = [this.$wire.requestText.trim(), result.text].filter(Boolean).join(' ');
                if (value.length > 2500) {
                    this.message = 'O pedido excedeu 2.500 caracteres. Tente uma gravação mais curta.';
                    return;
                }
                this.$wire.$set('requestText', value, false);
                this.message = 'Áudio transcrito. Confira o texto antes de continuar.';
            } catch {
                this.message = 'Falha ao processar a gravação. Tente novamente ou digite o pedido.';
            } finally {
                this.state = 'idle';
            }
        }
    }"
>
    <div class="flex flex-wrap items-center gap-2">
        <x-filament::button type="button" color="gray" outlined :icon="\Filament\Support\Icons\Heroicon::OutlinedMicrophone"
            x-show="state === 'idle'" x-on:click="start()" wire:loading.attr="disabled">
            Gravar comando de voz
        </x-filament::button>
        <template x-if="state === 'recording'">
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-sm font-medium" x-text="'Gravando · ' + elapsed + ' s'"></span>
                <x-filament::button type="button" x-on:click="stop(false)">Parar e transcrever</x-filament::button>
                <x-filament::button type="button" color="gray" x-on:click="stop(true)">Descartar</x-filament::button>
            </div>
        </template>
        <span class="text-sm" role="status" x-text="state === 'waiting' ? 'Aguardando permissão…' : (state === 'sending' ? 'Transcrevendo…' : message)"></span>
    </div>
    <p class="text-xs text-gray-500 dark:text-gray-400">Ao parar ou atingir {{ $limit }} s, o áudio é enviado ao OpenRouter para transcrição. Descarte antes disso para cancelar.</p>
</div>
