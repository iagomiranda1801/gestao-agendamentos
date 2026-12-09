<?php

namespace App\Livewire\Signup;

use App\Enums\BillingInterval;
use App\Enums\CompanyModule;
use App\Enums\CompanyProfile;
use App\Filament\App\Pages\Dashboard;
use App\Services\Company\CompanyProvisioningService;
use App\Services\Company\CompanySubscriptionService;
use App\Support\CompanyDateTime;
use App\Support\Segment;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.signup')]
class CompanySignupWizard extends Component
{
    public const STEP_COMPANY = 'company';

    public const STEP_MODULES = 'modules';

    public const STEP_ADMIN = 'admin';

    public const STEP_REVIEW = 'review';

    protected const TIMEZONE_RULES = ['required', 'string', 'max:255', 'timezone:all_with_bc'];

    public string $step = self::STEP_COMPANY;

    public string $companyName = '';

    public string $companySlug = '';

    public ?string $companyEmail = null;

    public ?string $companyPhone = null;

    public string $timezone = CompanyDateTime::DEFAULT_TIMEZONE;

    public string $businessProfile = CompanyProfile::Professional->value;

    /** @var list<string> */
    public array $selectedModules = [];

    public string $billingInterval = BillingInterval::Monthly->value;

    public string $adminName = '';

    public string $adminEmail = '';

    public string $adminPassword = '';

    public string $adminPasswordConfirmation = '';

    public function mount(): void
    {
        $requestedProfile = CompanyProfile::tryFrom((string) request()->query('perfil', ''))?->value;

        $this->businessProfile = $this->segmentProfile() ?? $requestedProfile ?? $this->businessProfile;
        $this->selectedModules = $this->profileModules($this->businessProfile);
    }

    public function segmentProfile(): ?string
    {
        $segment = Segment::current();

        return $segment === null ? null : (Segment::get($segment, 'profiles', [])[0] ?? null);
    }

    public function hasSegmentProfile(): bool
    {
        return $this->segmentProfile() !== null;
    }

    public function updatedCompanyName(string $value): void
    {
        if (blank($this->companySlug) || $this->companySlug === Str::slug($this->companyName)) {
            $this->companySlug = Str::slug($value);
        }
    }

    public function goToCompanyStep(): void
    {
        $this->step = self::STEP_COMPANY;
    }

    public function goToModulesStep(): void
    {
        $this->validate([
            'companyName' => ['required', 'string', 'max:255'],
            'companySlug' => ['required', 'string', 'max:255', 'alpha_dash', 'unique:companies,slug'],
            'companyEmail' => ['nullable', 'email', 'max:255'],
            'companyPhone' => ['nullable', 'string', 'max:255'],
            'timezone' => self::TIMEZONE_RULES,
        ]);

        $this->step = self::STEP_MODULES;
    }

    public function goToAdminStep(): void
    {
        $this->validateModules();

        $this->step = self::STEP_ADMIN;
    }

    public function updatedBusinessProfile(string $value): void
    {
        $this->businessProfile = $this->segmentProfile() ?? $value;
        $this->selectedModules = $this->profileModules($this->businessProfile);
    }

    public function goToReviewStep(): void
    {
        $this->validate([
            'adminName' => ['required', 'string', 'max:255'],
            'adminEmail' => ['required', 'email', 'max:255', 'unique:users,email'],
            'adminPassword' => ['required', 'same:adminPasswordConfirmation', Password::defaults()],
        ]);

        $this->step = self::STEP_REVIEW;
    }

    public function submit(CompanyProvisioningService $provisioningService): void
    {
        if ($this->step !== self::STEP_REVIEW) {
            return;
        }

        $this->goToReviewStep();
        $this->validate(['timezone' => self::TIMEZONE_RULES]);
        $this->validateModules();

        $this->businessProfile = $this->segmentProfile() ?? $this->businessProfile;

        $result = $provisioningService->provision([
            'name' => $this->companyName,
            'slug' => $this->companySlug,
            'email' => $this->companyEmail,
            'phone' => $this->companyPhone,
            'timezone' => $this->timezone,
            'business_profile' => $this->businessProfile,
            'enabled_modules' => $this->selectedModules,
            'billing_interval' => $this->selectedBillingInterval(),
            'admin_name' => $this->adminName,
            'admin_email' => $this->adminEmail,
            'admin_password' => $this->adminPassword,
        ]);

        Auth::login($result['user']);

        $segment = Segment::current();
        $panelId = $segment !== null ? Segment::panelId($segment) : Segment::panelIdForCompany($result['company']);

        Filament::setCurrentPanel($panelId);
        Filament::setTenant($result['company'], isQuiet: true);

        $this->redirect(Dashboard::getUrl(['tenant' => $result['company']], panel: $panelId));
    }

    /**
     * @return array<string, string>
     */
    public function moduleOptions(): array
    {
        return CompanyModule::options(includePilot: false);
    }

    protected function validateModules(): void
    {
        $this->validate([
            'selectedModules' => ['required', 'array', 'min:1'],
            'selectedModules.*' => [Rule::in(array_keys($this->moduleOptions()))],
        ]);
    }

    /**
     * @return array<string, int>
     */
    public function modulePrices(): array
    {
        return collect($this->subscriptions()->quoteItems(
            array_keys($this->moduleOptions()),
            $this->selectedBillingInterval(),
        ))->mapWithKeys(fn (array $item): array => [$item['module'] => $item['price_cents']])->all();
    }

    public function selectedTotalCents(): int
    {
        return $this->subscriptions()->quoteCents($this->selectedModules, $this->selectedBillingInterval());
    }

    public function selectedBillingInterval(): BillingInterval
    {
        return BillingInterval::tryFrom($this->billingInterval) ?? BillingInterval::Monthly;
    }

    /** @return array<string, string> */
    public function billingIntervalOptions(): array
    {
        return BillingInterval::options();
    }

    public function formatPrice(int $cents): string
    {
        return $this->subscriptions()->formatReais($cents);
    }

    protected function subscriptions(): CompanySubscriptionService
    {
        return app(CompanySubscriptionService::class);
    }

    /**
     * @return array<string, string>
     */
    public function moduleDescriptions(): array
    {
        return collect(CompanyModule::standardModules())
            ->mapWithKeys(fn (CompanyModule $module) => [$module->value => $module->description()])
            ->all();
    }

    /** @return list<string> */
    public function profileModules(string $profile): array
    {
        $selected = CompanyProfile::tryFrom($profile) ?? CompanyProfile::Custom;

        return collect($selected->defaultModules())->map(fn (CompanyModule $module) => $module->value)->all();
    }

    /** @return array<string, string> */
    public function profileOptions(): array
    {
        return CompanyProfile::options();
    }

    public function profileDescription(): string
    {
        return (CompanyProfile::tryFrom($this->businessProfile) ?? CompanyProfile::Custom)->description();
    }

    public function render()
    {
        return view('livewire.signup.company-signup-wizard');
    }
}
