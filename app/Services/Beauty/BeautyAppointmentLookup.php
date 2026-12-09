<?php

namespace App\Services\Beauty;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Client;
use App\Models\Company;
use App\Models\Service;
use App\Models\TattooAiConversation;
use App\Support\CompanyDateTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class BeautyAppointmentLookup
{
    public static function requested(string $message, array $definition = []): bool
    {
        $text = BeautyServiceMenu::normalize($message);
        $mentionsAppointment = (bool) preg_match('/\b(horarios?|agendamentos?|sessoes|sessao|procedimentos?|manicure|pedicure|corte|escova|massagem)\b/', $text)
            || collect(BeautyServiceMenu::options($definition))->contains(fn (array $option): bool => BeautyServiceMenu::matches($option, $text));
        if (! $mentionsAppointment) {
            return false;
        }

        $patterns = [
            '(?:pra|para) quando (?:ficou|esta marcad[oa]|foi (?:marcad[oa]|agendad[oa]))',
            '(?:ficou|esta (?:marcad[oa]|confirmad[oa])|agendad[oa]) (?:pra|para) quando',
            '(?:quando|que dia|qual (?:e )?(?:o dia|a data)|que horas|qual(?: e)? (?:o )?horario) (?:ficou|esta marcad[oa]|e (?:o |a )?(?:meu|minha)|foi (?:marcad[oa]|agendad[oa]))',
            '(?:qual(?: e)? (?:o )?|quando e (?:o )?)(?:meu|minha) (?:proximo |proxima )?(?:horario|agendamento|sessao)',
            '(?:qual(?: e)?|me diz|quero saber|pode ver|consegue ver) (?:o dia |a data |o horario )?(?:do meu|da minha) ',
            '(?:ja )?tenho (?:algum |um )?(?:horario|agendamento|procedimento) (?:marcado|agendado)',
            '(?:qual|quais) (?:e |sao )?(?:os )?meus (?:proximos )?(?:horarios|agendamentos)',
        ];

        return (bool) preg_match('/\b(?:'.implode('|', $patterns).')\b/', $text);
    }

    public function reply(TattooAiConversation $conversation, string $message, array $definition): ?string
    {
        $company = $conversation->company;
        $phones = $this->phoneVariants($conversation->phone_normalized);
        $clients = Client::query()->where('company_id', $company->id)->whereIn('phone_normalized', $phones)
            ->limit(2)->get(['id', 'is_active']);

        if ($clients->count() > 1) {
            return null;
        }
        $client = $clients->first();
        if (! $client?->is_active) {
            return $this->notFound();
        }

        $services = Service::query()->where('company_id', $company->id)->get(['id', 'name']);
        $text = BeautyServiceMenu::normalize($message);
        $query = Appointment::query()->where('company_id', $company->id)->where('client_id', $client->id)
            ->whereHas('client', fn (Builder $query) => $query->where('company_id', $company->id)
                ->where('is_active', true)->whereIn('phone_normalized', $phones))
            ->whereIn('status', [AppointmentStatus::Confirmed, AppointmentStatus::Pending])
            ->where('start_at', '>=', CompanyDateTime::nowUtc());

        $this->applyPeriod($query, $company, $text);
        $serviceIds = $this->requestedServices($text, $definition, $services);
        if ($serviceIds !== null) {
            $query->whereIn('service_id', $serviceIds);
        }

        $appointments = $query->orderBy('start_at')->orderBy('id')->limit(6)
            ->get(['id', 'start_at', 'status', 'service_id', 'service_name_snapshot']);
        if ($appointments->isEmpty()) {
            return $this->notFound();
        }

        $entries = $appointments->take(5)->map(function (Appointment $appointment) use ($company, $services): string {
            $name = $appointment->service_name_snapshot ?: $services->firstWhere('id', $appointment->service_id)?->name;
            $local = CompanyDateTime::utcToLocal($company, $appointment->start_at);
            $when = $local->locale('pt_BR')->isoFormat('dddd, DD/MM/YYYY').' às '.$local->format('H:i');
            $status = $appointment->status === AppointmentStatus::Pending ? ' (aguardando confirmação)' : '';

            return ($name ? $name.' — ' : '').$when.$status;
        });

        return $entries->count() === 1
            ? 'Encontrei seu horário 😊 '.$entries->first().'.'
            : "Aqui estão seus próximos horários marcados neste WhatsApp:\n\n• ".$entries->implode("\n• ");
    }

    /** Compare the same number with and without the Brazilian country code. */
    private function phoneVariants(string $phone): array
    {
        if (str_starts_with($phone, '55') && in_array(strlen($phone), [12, 13], true)) {
            return [$phone, substr($phone, 2)];
        }

        return in_array(strlen($phone), [10, 11], true) ? [$phone, '55'.$phone] : [$phone];
    }

    private function applyPeriod(Builder $query, Company $company, string $text): void
    {
        $now = CompanyDateTime::nowLocal($company);
        if (preg_match('/\b(?:proximo mes|mes que vem)\b/', $text)) {
            $start = $now->startOfMonth()->addMonth();
            $end = $start->addMonth();
        } elseif (preg_match('/\b(?:esse|este|nesse|neste|deste|desse) mes\b/', $text)) {
            $start = $now->startOfMonth();
            $end = $start->addMonth();
        } elseif (preg_match('/\b(hoje|amanha)\b/', $text, $match)) {
            $start = $now->startOfDay()->addDays($match[1] === 'hoje' ? 0 : 1);
            $end = $start->addDay();
        } else {
            return;
        }

        $query->where('start_at', '>=', CompanyDateTime::localToUtc($company, $start))
            ->where('start_at', '<', CompanyDateTime::localToUtc($company, $end));
    }

    private function requestedServices(string $text, array $definition, Collection $services): ?array
    {
        $groups = BeautyServiceMenu::options($definition);
        $specific = $services->filter(function (Service $service) use ($text, $groups): bool {
            $name = BeautyServiceMenu::normalize($service->name);

            return $name !== '' && str_contains(' '.$text.' ', ' '.$name.' ')
                && ! collect($groups)->contains(fn (array $group): bool => BeautyServiceMenu::normalize($group['label']) === $name);
        });
        if ($specific->isNotEmpty()) {
            return $specific->pluck('id')->all();
        }

        foreach ([...$groups, ...BeautyServiceMenu::defaults()] as $group) {
            if (BeautyServiceMenu::matches($group, $text)) {
                return BeautyServiceMenu::services($group, $services)->pluck('id')->all();
            }
        }

        return null;
    }

    private function notFound(): string
    {
        return 'Não encontrei um horário marcado para esse pedido com este número de WhatsApp. Se foi agendado com outro número, diga “falar com a equipe” pra gente conferir.';
    }
}
