<?php

namespace App\Filament\App\Resources\TeamMembers\Pages;

use App\Enums\CompanyPermission;
use App\Enums\CompanyRole;
use App\Filament\App\Resources\Pages\EditRecord;
use App\Filament\App\Resources\TeamMembers\TeamMemberResource;
use App\Models\Company;
use App\Services\Company\CompanyPermissionService;
use App\Services\Company\CompanyTeamService;
use Filament\Facades\Filament;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Model;

class EditTeamMember extends EditRecord
{
    protected static string $resource = TeamMemberResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    public function getMaxContentWidth(): Width|string|null
    {
        return Width::Full;
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $membership = $this->record->companies()->where('companies.id', Filament::getTenant()?->getKey())->first()?->pivot;
        $role = $membership?->role;
        $data['role'] = ($role instanceof CompanyRole ? $role : CompanyRole::tryFrom((string) $role))?->value;
        $data['membership_active'] = (bool) $membership?->is_active;
        $data['use_role_defaults'] = false;
        $company = Filament::getTenant();
        $access = app(CompanyPermissionService::class);
        $data['permissions'] = $access->configuredPermissions($this->record, $company);
        $data['agenda_scope'] = $access->agendaScope($this->record, $company);
        $data['professional_id'] = $access->professionalId($this->record, $company);
        $data['permission_groups'] = $company instanceof Company
            ? CompanyPermission::splitIntoGroups($company, $data['permissions'])
            : [];

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return TeamMemberResource::syncFormPermissions($data);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Company $company */ $company = Filament::getTenant();

        return app(CompanyTeamService::class)->update($company, $record, $data);
    }
}
