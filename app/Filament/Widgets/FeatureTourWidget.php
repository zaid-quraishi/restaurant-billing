<?php

namespace App\Filament\Widgets;

use App\Models\Setting;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;

// Shows a new owner what the app can do. Dismissible for good; the flag lives in the
// Setting::onboarding json next to the wizard's own state.
class FeatureTourWidget extends Widget
{
    protected string $view = 'filament.widgets.feature-tour-widget';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = -2;

    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        $onboarding = (array) (Setting::current()->onboarding ?? []);

        return empty($onboarding['tour_dismissed']);
    }

    public function dismiss(): void
    {
        $settings = Setting::current();
        $onboarding = (array) ($settings->onboarding ?? []);
        $onboarding['tour_dismissed'] = true;
        $settings->update(['onboarding' => $onboarding]);

        // Dismissal must never feel like losing something: tell the owner where
        // this lives permanently (the Getting Started page, always in the nav).
        Notification::make()
            ->title('Tour hidden')
            ->body('You can find this any time under "Getting started" at the bottom of the sidebar.')
            ->success()
            ->send();
    }
}
