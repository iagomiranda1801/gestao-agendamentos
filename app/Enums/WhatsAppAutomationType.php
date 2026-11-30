<?php

namespace App\Enums;

enum WhatsAppAutomationType: string
{
    case Reminder = 'reminder';
    case AfterSales = 'after_sales';
    case WinBack = 'win_back';
    case Birthday = 'birthday';

    public function label(): string
    {
        return match ($this) {
            self::Reminder => 'Lembrete de horário',
            self::AfterSales => 'Pós-venda',
            self::WinBack => 'Reconquista',
            self::Birthday => 'Aniversário',
        };
    }

    public function requiresMarketingOptIn(): bool
    {
        return in_array($this, [self::WinBack, self::Birthday], true);
    }

    public function delayUnitLabel(): string
    {
        return match ($this) {
            self::Reminder => 'horas antes',
            self::AfterSales => 'horas depois',
            self::WinBack => 'dias sem visita',
            self::Birthday => 'horário de envio',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $type) => [$type->value => $type->label()])
            ->all();
    }
}
