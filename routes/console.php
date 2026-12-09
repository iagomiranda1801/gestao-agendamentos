<?php

use App\Services\Beauty\BeautyInboundEnvelope;
use Illuminate\Support\Facades\Schedule;

Schedule::command('finance:generate-recurring-payables')->daily();
Schedule::command('subscriptions:expire')->daily();
Schedule::command('subscriptions:issue-due-invoices')->daily();
Schedule::command('whatsapp:process-automations')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('tattoo:send-quote-followups')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('whatsapp:requeue-stuck-campaigns')->everyFiveMinutes();
Schedule::command('whatsapp:cleanup-bot-conversations')->hourly();
Schedule::call(BeautyInboundEnvelope::prune(...))->name('beauty-ai:prune-inbound-envelopes')->everyMinute();
Schedule::command('telescope:prune --hours=24')->hourly();
Schedule::command('horizon:snapshot')->everyFiveMinutes();
