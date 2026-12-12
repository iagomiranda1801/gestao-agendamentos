<?php

namespace App\Enums;

enum CompanyModule: string
{
    case ServiceOrders = 'service_orders';
    case Scheduling = 'scheduling';
    case ClinicalRecords = 'clinical_records';
    case Stock = 'stock';
    case Finance = 'finance';
    case Sales = 'sales';
    case WhatsApp = 'whatsapp';
    case Marketing = 'marketing';
    case Orders = 'orders';
    case AudioTranscription = 'audio_transcription';
    case UsageGuides = 'usage_guides';
    case AiAssistant = 'ai_assistant';

    public function label(): string
    {
        return match ($this) {
            self::ServiceOrders => 'Ordens de serviço',
            self::Scheduling => 'Agenda',
            self::ClinicalRecords => 'Prontuário clínico',
            self::Stock => 'Estoque',
            self::Finance => 'Financeiro',
            self::Sales => 'Vendas/PDV',
            self::WhatsApp => 'WhatsApp operacional',
            self::Marketing => 'Marketing',
            self::Orders => 'Pedidos',
            self::AudioTranscription => 'Transcrição de Áudio',
            self::UsageGuides => 'Guias de Uso',
            self::AiAssistant => 'Assistente IA',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::ServiceOrders => 'Recebimento de aparelhos, orçamentos, consertos e entrega.',
            self::Scheduling => 'Agenda, agendamentos, bloqueios, atendimentos e configurações da agenda.',
            self::ClinicalRecords => 'Pacientes, anamneses, alertas, evoluções, documentos e, na odontologia, odontograma e planos de tratamento.',
            self::Stock => 'Produtos, fornecedores, compras, ajustes e movimentações de estoque.',
            self::Finance => 'Contas a pagar/receber, caixa, transferências, relatórios e configurações financeiras.',
            self::Sales => 'Venda rápida, PDV, carrinho de produtos e checkout.',
            self::WhatsApp => 'Conexão do WhatsApp e mensagens operacionais de agendamento.',
            self::Marketing => 'Campanhas, automações de reconquista, listas e comunicação promocional com clientes.',
            self::Orders => 'Cardápio online, pedidos para retirada ou entrega e tela da cozinha.',
            self::AudioTranscription => 'Converte voz em texto pelo OpenRouter. Configure a chave, os canais e a franquia nesta página.',
            self::UsageGuides => 'Tutoriais interativos nas telas da empresa, com progresso individual. Funciona sem o Assistente IA.',
            self::AiAssistant => 'Preenchimento assistido de clientes, produtos, compras e despesas. Liberação manual por empresa.',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(bool $includePilot = true): array
    {
        return collect($includePilot ? self::cases() : self::standardModules())
            ->mapWithKeys(fn (self $module) => [$module->value => $module->label()])
            ->all();
    }

    /**
     * @return list<self>
     */
    public static function billingPreset(string $preset): array
    {
        return match ($preset) {
            'essential' => [self::Scheduling, self::WhatsApp],
            'professional' => [self::Scheduling, self::WhatsApp, self::Finance, self::Sales, self::Stock],
            'complete' => self::standardModules(),
            default => [self::Scheduling],
        };
    }

    /** @return list<self> */
    public static function standardModules(): array
    {
        return array_values(array_filter(self::cases(), fn (self $module): bool => ! in_array($module, [self::AiAssistant, self::UsageGuides, self::AudioTranscription], true)));
    }

    /**
     * @return list<self>
     */
    public static function trialDefaults(): array
    {
        return [self::Scheduling];
    }
}
