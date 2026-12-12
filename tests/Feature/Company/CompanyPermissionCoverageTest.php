<?php

namespace Tests\Feature\Company;

use App\Filament\App\Pages\BeautyAiFlowPage;
use App\Filament\App\Pages\OperationsAssistantPage;
use App\Filament\App\Pages\SubscriptionExpiredPage;
use App\Filament\App\Pages\UsageGuidesPage;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Resources\Resource;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

class CompanyPermissionCoverageTest extends TestCase
{
    /**
     * Pages with explicit access rules that do not use a single catalog permission.
     *
     * @var list<class-string>
     */
    private const EXPLICIT_ACCESS = [
        // BeautyFlowService checks the salon profile, WhatsApp and ManageSchedulingSettings.
        BeautyAiFlowPage::class,
        // Grant access through the permissions of each available operation.
        OperationsAssistantPage::class,
        UsageGuidesPage::class,
        SubscriptionExpiredPage::class,
    ];

    /**
     * App-panel resources and pages still waiting to be wired in later phases.
     * Shrink this list as each phase lands; it must be empty when the catalog is complete.
     *
     * @var list<class-string>
     */
    private const PENDING_COVERAGE = [];

    public function test_every_app_panel_resource_and_page_declares_a_permission_or_is_explicitly_listed(): void
    {
        $panel = Filament::getPanel('app');
        $discovered = [...$panel->getResources(), ...$panel->getPages()];
        sort($discovered);

        $uncovered = [];
        $pendingButCovered = [];
        $obsoletePending = [];

        foreach ($discovered as $class) {
            if ($this->isExcluded($class)) {
                $this->assertNotContains($class, self::PENDING_COVERAGE);
                $this->assertNotContains($class, self::EXPLICIT_ACCESS);

                continue;
            }

            $hasPermission = $this->declaresRequiredPermission($class);
            $hasExplicitAccess = in_array($class, self::EXPLICIT_ACCESS, true);
            $isPending = in_array($class, self::PENDING_COVERAGE, true);

            if ($hasPermission && $isPending) {
                $pendingButCovered[] = $class;
            }

            if (! $hasPermission && ! $hasExplicitAccess && ! $isPending) {
                $uncovered[] = $class;
            }

            if ($hasPermission && $hasExplicitAccess) {
                $uncovered[] = $class.' (allowlisted but already declares a permission)';
            }
        }

        foreach (self::PENDING_COVERAGE as $class) {
            if (! in_array($class, $discovered, true)) {
                $obsoletePending[] = $class;
            }
        }

        foreach (self::EXPLICIT_ACCESS as $class) {
            $this->assertContains($class, $discovered, $class.' is allowlisted but not registered on the app panel.');
            $this->assertFalse($this->declaresRequiredPermission($class), $class.' is allowlisted and must not declare requiredPermission().');
        }

        $this->assertSame([], $uncovered, 'App-panel class missing a company permission, explicit access entry, or pending-coverage entry.');
        $this->assertSame([], $pendingButCovered, 'Remove from PENDING_COVERAGE; these classes already declare requiredPermission().');
        $this->assertSame([], $obsoletePending, 'Remove from PENDING_COVERAGE; these classes are not registered on the app panel.');
    }

    private function isExcluded(string $class): bool
    {
        return str_contains($class, '\\Auth\\')
            || str_contains($class, '\\Concerns\\')
            || ! (is_subclass_of($class, Resource::class) || is_subclass_of($class, Page::class));
    }

    private function declaresRequiredPermission(string $class): bool
    {
        if (! method_exists($class, 'requiredPermission')) {
            return false;
        }

        $method = new ReflectionMethod($class, 'requiredPermission');

        return $method->getDeclaringClass()->getName() === $class
            || (new ReflectionClass($class))->hasMethod('requiredPermission');
    }
}
