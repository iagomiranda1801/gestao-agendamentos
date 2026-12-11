<?php

namespace App\Services\Beauty;

use App\Models\Company;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BeautyFlowDefinition
{
    public const BOOKING_AUTOMATIC = 'automatic';

    public const BOOKING_TEAM = 'team';

    public const BOOKING_MODES = [
        self::BOOKING_AUTOMATIC => 'Agendar automaticamente',
        self::BOOKING_TEAM => 'Encaminhar para a equipe',
    ];

    public const BOOKING_HANDOFF = 'Beleza, vou chamar a equipe do salão pra conferir os horários com você.';

    public const DESTINATIONS = [
        'aftercare' => 'Dúvida sobre procedimento já feito',
        'information' => 'Informações sobre procedimentos',
        'products' => 'Produtos',
        'booking' => 'Agendamento',
        'other' => 'Outro assunto',
        'reception' => 'Recepção',
        'reschedule' => 'Remarcar ou cancelar',
    ];

    public const OPENINGS = [
        'aftercare' => 'Me conta qual foi o procedimento e o que aconteceu?',
        'information' => 'Claro! Sobre qual procedimento você quer saber?',
        'products' => 'Posso te mostrar os produtos do salão.',
        'booking' => 'Claro, vamos ver um horário pra você! Qual procedimento você quer agendar?',
        'other' => 'Claro, me conta. Sobre o que você quer falar?',
        'reception' => 'Vou chamar a recepção pra te ajudar.',
        'reschedule' => 'Vou chamar a equipe pra te ajudar com esse horário.',
    ];

    public static function defaults(): array
    {
        return [
            'greeting' => 'Oi! Tudo bem? 😊 Como posso te ajudar hoje?',
            'options' => [
                ['label' => 'Já fiz um procedimento e tenho uma dúvida', 'destination' => 'aftercare', 'enabled' => true],
                ['label' => 'Quero saber mais sobre um procedimento', 'destination' => 'information', 'enabled' => true],
                ['label' => 'Quero agendar um horário', 'destination' => 'booking', 'enabled' => true],
                ['label' => 'Quero falar de outro assunto', 'destination' => 'other', 'enabled' => true],
            ],
            'openings' => self::OPENINGS,
            'services' => BeautyServiceMenu::defaults(),
            'booking_mode' => self::BOOKING_AUTOMATIC,
        ];
    }

    public static function validate(array $definition, Company $company): array
    {
        $definition = self::withDefaults($definition);
        $definition = Validator::make(['data' => $definition], [
            'data.greeting' => ['required', 'string', 'max:300'],
            'data.options' => ['required', 'array', 'min:1', 'max:9'],
            'data.options.*' => ['array:label,destination,enabled'],
            'data.options.*.label' => ['required', 'string', 'max:120'],
            'data.options.*.destination' => ['required', Rule::in(array_keys(self::DESTINATIONS))],
            'data.options.*.enabled' => ['required', 'boolean'],
            'data.openings' => ['required', 'array:'.implode(',', array_keys(self::DESTINATIONS))],
            'data.openings.*' => ['nullable', 'string', 'max:400'],
            'data.booking_mode' => ['required', Rule::in(array_keys(self::BOOKING_MODES))],
            'data.services' => ['required', 'array', 'min:1', 'max:9'],
            'data.services.*' => ['array:label,category,service_ids'],
            'data.services.*.label' => ['required', 'string', 'max:120'],
            'data.services.*.category' => ['nullable', Rule::in(array_keys(BeautyServiceMenu::LABELS))],
            'data.services.*.service_ids' => ['nullable', 'array', 'max:25'],
            'data.services.*.service_ids.*' => ['integer', Rule::exists('services', 'id')->where('company_id', $company->id)],
        ])->validate()['data'];

        $definition['options'] = array_values($definition['options']);
        $enabled = self::options($definition);
        $labels = array_map(fn (array $option): string => self::normalizeLabel($option['label']), $enabled);
        if ($enabled === [] || in_array('', $labels, true) || count(array_unique($labels)) !== count($labels)) {
            throw ValidationException::withMessages(['data.options' => 'Ative ao menos uma opção e use textos diferentes nas opções ativas.']);
        }
        $definition['services'] = array_values($definition['services']);
        $serviceLabels = array_map(BeautyServiceMenu::normalize(...), BeautyServiceMenu::labels($definition));
        if (in_array('', $serviceLabels, true) || count(array_unique($serviceLabels)) !== count($serviceLabels)) {
            throw ValidationException::withMessages(['data.services' => 'Use um nome diferente para cada serviço da lista.']);
        }

        return $definition;
    }

    public static function withDefaults(array $definition): array
    {
        return $definition + [
            'services' => BeautyServiceMenu::defaults(),
            'booking_mode' => self::BOOKING_AUTOMATIC,
        ];
    }

    public static function menu(array $definition): string
    {
        $lines = [];
        foreach (self::options($definition) as $index => $option) {
            $lines[] = ($index + 1).'. '.trim($option['label']);
        }

        return trim($definition['greeting'])."\n\n".implode("\n", $lines)."\n\nPode mandar o número ou me contar por aqui mesmo.";
    }

    public static function selection(array $definition, string $text): ?string
    {
        $options = self::options($definition);
        if (preg_match('/^(?:opcao )?([1-9])[).!]?$/', self::normalize($text), $match)) {
            return $options[(int) $match[1] - 1]['destination'] ?? null;
        }
        foreach ($options as $option) {
            if (self::normalizeLabel($text) === self::normalizeLabel($option['label'])) {
                return $option['destination'];
            }
        }

        return null;
    }

    public static function opening(array $definition, string $destination): string
    {
        return trim((string) ($definition['openings'][$destination] ?? '')) ?: self::OPENINGS[$destination];
    }

    public static function directDestination(string $text): ?string
    {
        $text = self::normalize($text);

        return match (true) {
            (bool) preg_match('/\b(remarcar|reagendar|reagendamento|desmarcar|cancelar|cancelamento|mudar meu horario)\b/', $text) => 'reschedule',
            (bool) preg_match('/\b(atendente|humano|recepcao|falar com (alguem|uma pessoa|a equipe))\b/', $text) => 'reception',
            (bool) preg_match('/\b(ja fiz (?:um |o )?procedimento|pos[- ]procedimento|cuidados (?:apos|depois do procedimento))\b/', $text) => 'aftercare',
            (bool) preg_match('/\b(outro assunto|outra coisa)\b/', $text) && str_word_count($text) <= 7 => 'other',
            (bool) preg_match('/\b(quanto custa|quanto (?:e|fica|tempo dura)|duracao|precos?|valores?|como funciona|saber mais|quero entender|informacoes? (?:sobre|do|da|dos|das)|(?:que|quais(?: (?:os|sao os))?) (?:servicos|procedimentos)|o que (?:voces|vcs|vc|voce) (?:faz|fazem)|horario de funcionamento|(?:abrem?|fecham?) que horas|que horas (?:abrem?|fecham?)|endereco|onde (?:fica|ficam)|localizacao|pix|cartao|pagamento|estacionamento)\b/', $text) => 'information',
            (bool) preg_match('/\b(agendar|agendamento|reservar|marcar)\b/', $text) || self::asksForAvailability($text) => 'booking',
            default => null,
        };
    }

    public static function asksForAvailability(string $text): bool
    {
        return (bool) preg_match('/\b(?:(?:tem|teria) (?:um |algum |alguma )?(?:horarios?|vagas?|disponibilidade)|(?:quais|alguns?) horarios livres|encaixe)\b/', self::normalize($text));
    }

    private static function options(array $definition): array
    {
        return array_values(array_filter($definition['options'], fn (array $option): bool => (bool) $option['enabled']));
    }

    private static function normalize(string $text): string
    {
        return Str::lower(Str::ascii(Str::squish($text)));
    }

    private static function normalizeLabel(string $text): string
    {
        return rtrim(self::normalize($text), '.!? ');
    }
}
