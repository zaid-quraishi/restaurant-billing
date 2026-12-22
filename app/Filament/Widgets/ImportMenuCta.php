<?php

namespace App\Filament\Widgets;

use App\Services\OnboardingState;
use Filament\Widgets\Widget;

// Suppressed while the onboarding wizard's checklist (GettingStartedWidget) is
// still active — "Import your menu" already covers this there.
class ImportMenuCta extends Widget
{
    protected string $view = 'filament.widgets.import-menu-cta';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = -1;

    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        return app(OnboardingState::class)->state()['status'] !== 'active';
    }
}
