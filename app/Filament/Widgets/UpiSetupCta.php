<?php

namespace App\Filament\Widgets;

use App\Models\Setting;
use App\Services\OnboardingState;
use Filament\Widgets\Widget;

// Dashboard nudge: hidden once a real UPI ID is set. Keeps a fresh install
// from silently taking orders nobody can get paid for. Suppressed while the
// onboarding wizard's checklist (GettingStartedWidget) is still active —
// "Add business details" already covers UPI there; showing both is noise.
class UpiSetupCta extends Widget
{
    protected string $view = 'filament.widgets.upi-setup-cta';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = -2;

    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        if (app(OnboardingState::class)->state()['status'] === 'active') {
            return false;
        }

        return blank(Setting::current()->upi_id);
    }
}
