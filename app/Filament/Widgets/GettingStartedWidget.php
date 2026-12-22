<?php

namespace App\Filament\Widgets;

use App\Services\OnboardingState;
use Filament\Widgets\Widget;

// The onboarding wizard's "come back later" surface — not a modal, not a
// gate. Every row is live-derived (OnboardingState::progress), so ticking a
// box outside /welcome (e.g. adding staff from the normal Staff resource)
// updates this without ever reopening the wizard. Auto-hides once complete
// or dismissed; auto-marks complete at 4/4 so nobody has to click "Done".
class GettingStartedWidget extends Widget
{
    protected string $view = 'filament.widgets.getting-started-widget';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = -3;

    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        $s = app(OnboardingState::class);

        return $s->state()['status'] !== 'dismissed' && ! $s->isComplete();
    }

    public function getViewData(): array
    {
        $progress = app(OnboardingState::class)->progress();

        $steps = [
            ['key' => 'menu', 'label' => 'Import your menu', 'step' => 2],
            ['key' => 'logo', 'label' => 'Add your logo & colours', 'step' => 3],
            ['key' => 'business', 'label' => 'Add business details', 'step' => 5],
            ['key' => 'staff', 'label' => 'Add your team', 'step' => 6],
        ];

        return [
            'steps' => $steps,
            'progress' => $progress,
            'done' => count(array_filter($progress)),
            'total' => count($steps),
        ];
    }
}
