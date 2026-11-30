<?php

namespace App\Services\Scheduling;

use App\Enums\CompanyPermission;
use App\Models\Company;
use App\Models\ScheduleBlock;
use App\Models\User;
use App\Services\Company\CompanyPermissionService;
use App\Support\CompanyDateTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ScheduleBlockService
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(Company $company, User $user, array $data): ScheduleBlock
    {
        $access = app(CompanyPermissionService::class);
        abort_unless($access->allows($user, $company, CompanyPermission::ManageScheduleBlocks)
            && $access->canAccessProfessional($user, $company, isset($data['professional_id']) ? (int) $data['professional_id'] : null), 403);

        return DB::transaction(function () use ($company, $user, $data): ScheduleBlock {
            $payload = $this->preparePayload($company, $data);
            $this->validatePayload($company, $payload);

            $block = new ScheduleBlock($payload);
            $block->company()->associate($company);
            $block->creator()->associate($user);
            $block->save();

            return $block->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Company $company, ScheduleBlock $block, array $data): ScheduleBlock
    {
        $actor = auth()->user();
        if ($actor instanceof User) {
            $access = app(CompanyPermissionService::class);
            abort_unless($access->allows($actor, $company, CompanyPermission::ManageScheduleBlocks)
                && $access->canAccessProfessional($actor, $company, $block->professional_id === null ? null : (int) $block->professional_id)
                && $access->canAccessProfessional($actor, $company, isset($data['professional_id']) ? (int) $data['professional_id'] : null), 403);
        }

        return DB::transaction(function () use ($company, $block, $data): ScheduleBlock {
            $this->ensureBelongsToCompany($company, $block);

            $payload = $this->preparePayload($company, $data);
            $this->validatePayload($company, $payload, $block);

            $block->fill($payload);
            $block->save();

            return $block->refresh();
        });
    }

    public function changeStatus(Company $company, ScheduleBlock $block, bool $isActive): ScheduleBlock
    {
        $actor = auth()->user();
        if ($actor instanceof User) {
            $access = app(CompanyPermissionService::class);
            abort_unless($access->allows($actor, $company, CompanyPermission::ManageScheduleBlocks)
                && $access->canAccessProfessional($actor, $company, $block->professional_id === null ? null : (int) $block->professional_id), 403);
        }
        $this->ensureBelongsToCompany($company, $block);
        $block->update(['is_active' => $isActive]);

        return $block->refresh();
    }

    public function ensureBelongsToCompany(Company $company, ScheduleBlock $block): void
    {
        if ((int) $block->company_id !== (int) $company->getKey()) {
            abort(404);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function preparePayload(Company $company, array $data): array
    {
        unset($data['company_id'], $data['created_by']);

        if ($data['is_all_day'] ?? false) {
            $data['start_time'] = '00:01';
            $data['end_time'] = '23:59';
        }

        if (isset($data['start_date'], $data['start_time'])) {
            $data['start_at'] = CompanyDateTime::localToUtc(
                $company,
                CompanyDateTime::parseLocal($company, $data['start_date'], $data['start_time']),
            );
            unset($data['start_date'], $data['start_time']);
        }

        if (isset($data['end_date'], $data['end_time'])) {
            $data['end_at'] = CompanyDateTime::localToUtc(
                $company,
                CompanyDateTime::parseLocal($company, $data['end_date'], $data['end_time']),
            );
            unset($data['end_date'], $data['end_time']);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function validatePayload(Company $company, array $payload, ?ScheduleBlock $ignore = null): void
    {
        if (! isset($payload['start_at'], $payload['end_at'])) {
            return;
        }

        $start = CarbonImmutable::parse($payload['start_at']);
        $end = CarbonImmutable::parse($payload['end_at']);

        if ($end <= $start) {
            throw ValidationException::withMessages([
                'end_at' => 'A data e hora final devem ser posteriores ao início.',
            ]);
        }

        if (filled($payload['professional_id'] ?? null)) {
            $exists = $company->professionals()
                ->whereKey($payload['professional_id'])
                ->exists();

            if (! $exists) {
                throw ValidationException::withMessages([
                    'professional_id' => 'Profissional inválido para esta empresa.',
                ]);
            }
        }
    }
}
