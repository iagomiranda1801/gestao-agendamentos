<?php

namespace App\Enums;

enum ClientRetentionBand: string
{
    case Late = 'late';
    case AtRisk = 'at_risk';
    case Lost = 'lost';

    public function label(): string
    {
        return match ($this) {
            self::Late => 'Atrasado',
            self::AtRisk => 'Em risco',
            self::Lost => 'Perdido',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Late => 'warning',
            self::AtRisk => 'danger',
            self::Lost => 'gray',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Late => 'Passou do ritmo, hora ideal de chamar',
            self::AtRisk => 'Já passou do dobro do ritmo',
            self::Lost => 'Mais de 90 dias sem vir',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $band) => [$band->value => $band->label()])
            ->all();
    }
}
