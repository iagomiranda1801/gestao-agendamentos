<?php

namespace App\Services\Clinical;

use App\Enums\CompanyPermission;
use App\Models\Client;
use App\Models\Company;
use App\Models\DentalClinicalEntry;
use App\Models\DentalClinicalEntryAddendum;
use App\Models\Professional;
use App\Models\User;
use App\Support\CompanyDateTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class DentalClinicalEntryService
{
    public const FUTURE_OCCURRENCE_MESSAGE = 'A data do atendimento não pode estar no futuro.';

    public function __construct(protected ClinicalAuthorizationService $authorization, protected ClinicalAuditService $audit) {}

    /** @param array<string, mixed> $data */
    public function createDraft(Company $company, Client $client, Professional $professional, User $user, array $data): DentalClinicalEntry
    {
        $this->authorization->authorize($user, $company, CompanyPermission::WriteClinicalRecords, $client);
        $this->authorization->assertCanActAsProfessional($user, $company, $professional);

        return DB::transaction(function () use ($company, $client, $professional, $user, $data): DentalClinicalEntry {
            unset($data['company_id'], $data['client_id'], $data['author_id'], $data['status'], $data['finalized_at']);
            $data += ['occurred_at' => CompanyDateTime::nowUtc(), 'status' => 'draft'];
            $data['occurred_at'] = $this->validOccurrence($data['occurred_at']);
            $entry = new DentalClinicalEntry($data);
            $entry->company_id = $company->getKey();
            $entry->client_id = $client->getKey();
            $entry->professional_id = $professional->getKey();
            $entry->author_id = $user->getKey();
            $entry->save();
            $this->audit->record($company, $client, $user, 'clinical_entry.created', $entry);

            return $entry->refresh();
        });
    }

    /** @param array<string, mixed> $data */
    public function updateDraft(Company $company, DentalClinicalEntry $entry, User $user, array $data): DentalClinicalEntry
    {
        $updated = DB::transaction(function () use ($company, $entry, $user, $data): DentalClinicalEntry {
            $locked = $this->lockEntry($company, $entry);
            $client = $this->clientFor($company, $locked);
            $this->authorization->authorize($user, $company, CompanyPermission::WriteClinicalRecords, $client);
            $this->assertDraftAndAuthor($locked, $user);
            $locked->update($this->draftChanges($locked, $data));
            $this->audit->record($company, $client, $user, 'clinical_entry.updated', $locked);

            return $locked;
        });

        return $entry->setRawAttributes($updated->getAttributes(), true);
    }

    /** @param array<string, mixed> $data */
    public function updateAndFinalize(Company $company, DentalClinicalEntry $entry, User $user, array $data): DentalClinicalEntry
    {
        return $this->finalizeEntry($company, $entry, $user, $data);
    }

    public function finalize(Company $company, DentalClinicalEntry $entry, User $user): DentalClinicalEntry
    {
        return $this->finalizeEntry($company, $entry, $user, null);
    }

    /** @param array<string, mixed>|null $data */
    protected function finalizeEntry(Company $company, DentalClinicalEntry $entry, User $user, ?array $data): DentalClinicalEntry
    {
        $finalized = DB::transaction(function () use ($company, $entry, $user, $data): DentalClinicalEntry {
            $locked = $this->lockEntry($company, $entry);
            $client = $this->clientFor($company, $locked);
            $this->authorization->authorize($user, $company, CompanyPermission::FinalizeClinicalRecords, $client);
            $this->assertDraftAndAuthor($locked, $user);

            if ($data !== null) {
                $this->authorization->authorize($user, $company, CompanyPermission::WriteClinicalRecords, $client);
            }
            $locked->fill($this->draftChanges($locked, $data ?? []));

            if (blank($locked->clinical_assessment) && blank($locked->procedure_performed)) {
                throw ValidationException::withMessages(['clinical_assessment' => 'Informe a avaliação clínica ou o procedimento realizado.']);
            }

            $changed = $locked->isDirty();
            $locked->update(['status' => 'finalized', 'finalized_at' => now()]);
            if ($changed) {
                $this->audit->record($company, $client, $user, 'clinical_entry.updated', $locked);
            }
            $this->audit->record($company, $client, $user, 'clinical_entry.finalized', $locked);

            return $locked;
        });

        return $entry->setRawAttributes($finalized->getAttributes(), true);
    }

    public function addAddendum(Company $company, DentalClinicalEntry $entry, User $user, string $reason, string $content): DentalClinicalEntryAddendum
    {
        $client = $this->clientFor($company, $entry);
        $this->authorization->authorize($user, $company, CompanyPermission::AddClinicalAddenda, $client);

        if ($entry->status !== 'finalized') {
            throw ValidationException::withMessages(['status' => 'Adendos só podem ser adicionados a evoluções finalizadas.']);
        }

        return DB::transaction(function () use ($company, $client, $entry, $user, $reason, $content): DentalClinicalEntryAddendum {
            $addendum = new DentalClinicalEntryAddendum(['reason' => $reason, 'content' => $content, 'recorded_at' => now()]);
            $addendum->company_id = $company->getKey();
            $addendum->clinical_entry_id = $entry->getKey();
            $addendum->author_id = $user->getKey();
            $addendum->save();
            $this->audit->record($company, $client, $user, 'clinical_entry.addendum_created', $addendum, ['clinical_entry_id' => $entry->getKey()]);

            return $addendum->refresh();
        });
    }

    public function deleteDraft(Company $company, DentalClinicalEntry $entry, User $user): bool
    {
        return DB::transaction(function () use ($company, $entry, $user): bool {
            $locked = $this->lockEntry($company, $entry);
            $client = $this->clientFor($company, $locked);
            $this->authorization->authorize($user, $company, CompanyPermission::WriteClinicalRecords, $client);
            $this->assertDraftAndAuthor($locked, $user);

            if (! $locked->delete()) {
                return false;
            }

            $this->audit->record($company, $client, $user, 'clinical_entry.deleted', $locked);

            return true;
        });
    }

    protected function lockEntry(Company $company, DentalClinicalEntry $entry): DentalClinicalEntry
    {
        return DentalClinicalEntry::query()->where('company_id', $company->getKey())
            ->whereKey($entry->getKey())->lockForUpdate()->firstOrFail();
    }

    /** @param array<string, mixed> $data */
    protected function draftChanges(DentalClinicalEntry $entry, array $data): array
    {
        unset($data['company_id'], $data['client_id'], $data['professional_id'], $data['author_id'],
            $data['appointment_id'], $data['attendance_id'], $data['status'], $data['finalized_at']);

        if (array_key_exists('occurred_at', $data)) {
            $data['occurred_at'] = $this->validOccurrence($data['occurred_at']);
        } else {
            $this->validOccurrence($entry->occurred_at);
        }

        return $data;
    }

    protected function validOccurrence(mixed $value): CarbonImmutable
    {
        Validator::make(['occurred_at' => $value], ['occurred_at' => ['required', 'date']], [], [
            'occurred_at' => 'data do atendimento',
        ])->validate();

        // Filament submits the clinical date in UTC. Other callers can supply an explicit offset.
        $occurredAt = CarbonImmutable::parse($value, 'UTC')->utc();

        if ($occurredAt->isAfter(CompanyDateTime::nowUtc())) {
            throw ValidationException::withMessages(['occurred_at' => self::FUTURE_OCCURRENCE_MESSAGE]);
        }

        return $occurredAt;
    }

    protected function clientFor(Company $company, DentalClinicalEntry $entry): Client
    {
        abort_unless((int) $entry->company_id === (int) $company->getKey(), 404);

        return Client::query()->where('company_id', $company->getKey())->findOrFail($entry->client_id);
    }

    protected function assertDraftAndAuthor(DentalClinicalEntry $entry, User $user): void
    {
        if ($entry->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Evoluções finalizadas são imutáveis. Use um adendo.']);
        }
        abort_unless((int) $entry->author_id === (int) $user->getKey(), 403);
    }
}
