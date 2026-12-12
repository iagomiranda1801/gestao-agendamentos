<?php

namespace App\Filament\App\Concerns;

use App\Models\UsageGuideProgress;
use Livewire\Attributes\Locked;

trait HasFormGuide
{
    #[Locked]
    public ?int $guideStep = null;

    /** @return list<array{0: string, 1: string, 2: string, 3?: array<string, string>}> */
    abstract protected function guideSteps(): array;

    public function mountHasFormGuide(): void
    {
        if (request()->query('guia') === self::GUIDE->value && self::GUIDE->allowed()) {
            $this->startGuide();
        }
    }

    public function hydrateHasFormGuide(): void
    {
        if ($this->guideStep !== null && ! self::GUIDE->allowed()) {
            $this->closeGuide();
        }
    }

    public function startGuide(): void
    {
        abort_unless(self::GUIDE->allowed(), 403);

        UsageGuideProgress::start(self::GUIDE);
        $this->guideStep = 1;
    }

    public function closeGuide(): void
    {
        $this->guideStep = null;
        $this->dispatch('form-guide-closed');
    }

    public function previousGuideStep(): void
    {
        abort_unless(self::GUIDE->allowed() && $this->guideStep !== null, 403);
        $this->guideStep = max(1, $this->guideStep - 1);
    }

    public function advanceGuide(): void
    {
        abort_unless(self::GUIDE->allowed() && $this->guideStep !== null, 403);
        $steps = $this->guideSteps();
        $rules = $steps[$this->guideStep - 1][3] ?? [];
        if ($rules !== []) {
            $this->validate($rules, [
                'required' => 'Preencha este campo para continuar.',
                'gt' => 'Informe um valor maior que zero.',
                'min' => 'Confira o valor mínimo deste campo.',
            ]);
        }

        $this->guideStep = min(count($steps), $this->guideStep + 1);
    }

    protected function finishGuide(): void
    {
        if ($this->guideStep !== null) {
            UsageGuideProgress::complete(self::GUIDE);
            $this->closeGuide();
        }
    }
}
