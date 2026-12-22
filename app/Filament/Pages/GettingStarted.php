<?php

namespace App\Filament\Pages;

use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

// The feature tour's permanent home: the same cards FeatureTourWidget shows on the
// dashboard until the owner dismisses it.
class GettingStarted extends Page
{
    protected string $view = 'filament.pages.getting-started';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAcademicCap;

    protected static ?string $navigationLabel = 'Getting started';

    protected static ?string $title = 'Getting started';

    // Bottom of the sidebar — reference material, not a daily surface.
    protected static ?int $navigationSort = 90;
}
