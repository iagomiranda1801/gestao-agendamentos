<?php

namespace App\Filament\App\Resources\TeamMembers\Pages;

use App\Filament\App\Resources\Pages\CreateRecord;
use App\Filament\App\Resources\TeamMembers\TeamMemberResource;
use App\Models\Company;
use App\Services\Company\CompanyTeamService;
use Filament\Facades\Filament;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Model;

class CreateTeamMember extends CreateRecord
{
    protected static string $resource = TeamMemberResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    public function getMaxContentWidth(): Width|string|null
    {
        return Width::Full;
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return TeamMemberResource::syncFormPermissions($data);
    }

    protected function handleRecordCreation(array $data): Model
    {
        /** @var Company $company */ $company = Filament::getTenant();

        return app(CompanyTeamService::class)->create($company, $data);
    }
}
