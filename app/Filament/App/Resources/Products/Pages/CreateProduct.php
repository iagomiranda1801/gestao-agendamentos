<?php

namespace App\Filament\App\Resources\Products\Pages;

use App\Filament\App\Concerns\FillsFromOperationsAssistant;
use App\Filament\App\Resources\Pages\CreateRecord;
use App\Filament\App\Resources\Products\ProductResource;
use App\Models\Company;
use App\Services\Product\ProductService;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;

class CreateProduct extends CreateRecord
{
    use FillsFromOperationsAssistant;

    protected static string $resource = ProductResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        /** @var Company $company */
        $company = Filament::getTenant();

        return app(ProductService::class)->create($company, $data);
    }
}
