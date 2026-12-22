<?php

namespace App\Services;

use App\Models\MenuItem;
use App\Models\Setting;
use App\Models\User;

// Single source of truth for "how far along is this restaurant's first-run
// setup?" — shared by the /welcome island and the dashboard checklist widget.
//
// Persist only what can't be derived (has the owner seen the wizard,
// which optional steps did they explicitly skip). Everything else — menu
// imported? logo set? — is derived live from data that already exists, so it
// self-updates even when the owner does the thing from the normal admin UI
// instead of from /welcome (e.g. adds staff via the Staff resource).
class OnboardingState
{
    private const DEFAULTS = [
        'status' => 'active',       // active | completed | dismissed
        'current_step' => 1,
        'skipped' => [],
        'started_at' => null,
        'completed_at' => null,
    ];

    public function state(): array
    {
        return array_merge(self::DEFAULTS, (array) (Setting::current()->onboarding ?? []));
    }

    /** Live-derived completion for the four checklist rows — never stored. */
    public function progress(): array
    {
        $s = Setting::current();

        return [
            'menu' => MenuItem::query()->exists(),
            'logo' => filled($s->logo_path),
            'business' => filled($s->address) || filled($s->phone) || filled($s->hours) || filled($s->upi_id) || filled($s->upi_name),
            'staff' => User::query()->where('role', '!=', 'owner')->exists(),
        ];
    }

    public function isComplete(): bool
    {
        return ! in_array(false, $this->progress(), true);
    }

    public function start(): void
    {
        $state = $this->state();
        $state['started_at'] ??= now()->toIso8601String();
        $this->save($state);
    }

    // $step is one of menu|logo|business|staff (or null to just move the resume
    // pointer). $action is 'done' (un-skip, optionally advance) or 'skip'.
    public function advance(?string $step, string $action, ?int $currentStep = null): void
    {
        $state = $this->state();

        if ($step) {
            $state['skipped'] = array_values(array_diff($state['skipped'], [$step]));
            if ($action === 'skip') {
                $state['skipped'][] = $step;
            }
        }
        if ($currentStep !== null) {
            $state['current_step'] = $currentStep;
        }

        $this->save($state);
    }

    public function complete(): void
    {
        $state = $this->state();
        $state['status'] = 'completed';
        $state['completed_at'] = now()->toIso8601String();
        $this->save($state);
    }

    public function dismiss(): void
    {
        $state = $this->state();
        $state['status'] = 'dismissed';
        $this->save($state);
    }

    // Called opportunistically (island + widget) so a restaurant that finished
    // every step without ever hitting "Done" isn't nagged forever. Applies only
    // once the wizard has actually been opened (started_at set).
    public function maybeAutoComplete(): void
    {
        $state = $this->state();
        if ($state['status'] === 'active' && $state['started_at'] !== null && $this->isComplete()) {
            $this->complete();
        }
    }

    private function save(array $state): void
    {
        Setting::current()->update(['onboarding' => $state]);
    }
}
