<?php

namespace App\Policies;

use App\Enums\CompanyPermission;
use App\Enums\CompanyRole;
use App\Enums\StockDocumentType;
use App\Models\StockDocument;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyRecords;

class StockDocumentPolicy
{
    use AuthorizesCompanyRecords;

    public function viewAny(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::CreatePurchases)
            || $this->allowsPermission($user, CompanyPermission::CreateStockAdjustments)
            || $this->allowsPermission($user, CompanyPermission::ImportNfe)
            || $this->allowsPermission($user, CompanyPermission::ViewStockMovements);
    }

    public function view(User $user, StockDocument $document): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $document->company)
            && $this->allowsForDocument($user, $document);
    }

    public function create(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::CreatePurchases)
            || $this->allowsPermission($user, CompanyPermission::CreateStockAdjustments)
            || $this->allowsPermission($user, CompanyPermission::ImportNfe);
    }

    public function update(User $user, StockDocument $document): bool
    {
        return $this->view($user, $document) && $this->canMutate($user, $document);
    }

    public function post(User $user, StockDocument $document): bool
    {
        return $this->update($user, $document) && $document->isDraft();
    }

    public function reverse(User $user, StockDocument $document): bool
    {
        if (! $document->isPosted()) {
            return false;
        }

        if ($document->type === StockDocumentType::Purchase) {
            return $this->canCancelPurchase($user, $document);
        }

        return $this->recordBelongsToAccessibleTenant($user, $document->company)
            && $this->allowsPermission($user, CompanyPermission::CreateStockAdjustments, $document->company);
    }

    public function delete(User $user, StockDocument $document): bool
    {
        return $document->type === StockDocumentType::Purchase
            && ! $document->isReversed()
            && $this->canCancelPurchase($user, $document);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    protected function canCancelPurchase(User $user, StockDocument $document): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $document->company)
            && $this->userCanManageRecords($user, $document->company, CompanyRole::CompanyAdmin, CompanyRole::Manager)
            && $this->allowsPermission($user, CompanyPermission::CancelPurchases, $document->company);
    }

    protected function allowsForDocument(User $user, StockDocument $document): bool
    {
        if ($document->type === StockDocumentType::Purchase) {
            return $this->allowsPermission($user, CompanyPermission::CreatePurchases, $document->company)
                || $this->allowsPermission($user, CompanyPermission::CancelPurchases, $document->company)
                || $this->allowsPermission($user, CompanyPermission::ImportNfe, $document->company)
                || $this->allowsPermission($user, CompanyPermission::ViewStockMovements, $document->company);
        }

        return $this->allowsPermission($user, CompanyPermission::CreateStockAdjustments, $document->company)
            || $this->allowsPermission($user, CompanyPermission::ViewStockMovements, $document->company);
    }

    protected function canMutate(User $user, StockDocument $document): bool
    {
        if ($document->type === StockDocumentType::Purchase) {
            return $this->allowsPermission($user, CompanyPermission::CreatePurchases, $document->company)
                || $this->allowsPermission($user, CompanyPermission::ImportNfe, $document->company);
        }

        return $this->allowsPermission($user, CompanyPermission::CreateStockAdjustments, $document->company);
    }
}
