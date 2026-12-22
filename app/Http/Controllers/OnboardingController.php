<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Models\User;
use App\Services\OnboardingState;
use App\Support\ColorExtractor;
use App\Support\LogoProcessor;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// First-run onboarding wizard (/welcome). Owner-only.
class OnboardingController extends Controller
{
    /** Readable staff passwords, e.g. "mango-till-ember-4721" — easy to read aloud or hand over. */
    private const PASSWORD_WORDS = [
        'mango', 'tiger', 'comet', 'maple', 'ember', 'coral', 'delta', 'breeze',
        'amber', 'cedar', 'falcon', 'harbor', 'lotus', 'pepper', 'saffron', 'till',
        'ginger', 'clove', 'basil', 'chutney',
    ];

    /** The full-screen React wizard shell. */
    public function show()
    {
        app(OnboardingState::class)->start();

        return view('onboarding');
    }

    /** Everything the island needs to render — one request. */
    public function state(Request $request)
    {
        $onboarding = app(OnboardingState::class);
        $onboarding->maybeAutoComplete();

        $s = Setting::current();

        return response()->json([
            'owner_name' => $request->user()->name,
            'restaurant_name' => $s->upi_name ?: null,
            'logo_url' => $s->logoUrl(),
            'accent_color' => $s->accent_color,
            'onboarding' => $onboarding->state(),
            'progress' => $onboarding->progress(),
            'business' => [
                'address' => $s->address,
                'hours' => $s->hours,
                'phone' => $s->phone,
                'upi_id' => $s->upi_id,
                'upi_name' => $s->upi_name,
            ],
            'storefront_url' => url('/'),
            'login_url' => url('/login'),
        ]);
    }

    /**
     * Logo step: resize + store the file, then rank up to 5 accent candidates,
     * mirroring ManageUpi::save(). Persists ONLY logo_path — never accent_color,
     * so a greyscale re-upload can't silently wipe out a colour the owner already
     * chose (only chooseAccent() writes it). Deletes the previous logo file once the new one is committed,
     * so re-uploads don't leak orphaned files on the public disk.
     *
     * 20MB is a generous ceiling on the raw upload, not the stored size — every
     * upload is downscaled to ≤512px and re-encoded via LogoProcessor before it
     * ever reaches disk, so even a big phone photo lands as a lean PNG (tens of
     * KB). The mimes rule still narrows the upload to real bitmap images.
     */
    public function uploadLogo(Request $request)
    {
        $request->validate(['logo' => 'required|image|mimes:png,jpg,jpeg,webp|max:20480'], [
            'logo.image' => "That file isn't a photo or image we can read — please upload a PNG, JPG or WEBP.",
            'logo.mimes' => "That file isn't a photo or image we can read — please upload a PNG, JPG or WEBP.",
            'logo.max' => 'That image is too large — please upload a smaller PNG, JPG or WEBP.',
        ]);

        $old = Setting::current()->logo_path;

        $resized = LogoProcessor::resize($request->file('logo'));
        $path = 'logos/'.Str::random(40).'.png';
        Storage::disk('public')->put($path, $resized);
        $candidates = ColorExtractor::palette(Storage::disk('public')->path($path), 5);

        Setting::current()->update(['logo_path' => $path]);

        if ($old && $old !== $path) {
            Storage::disk('public')->delete($old);
        }

        return response()->json([
            'logo_url' => Setting::current()->logoUrl(),
            'accent' => $candidates[0] ?? null,
            'candidates' => $candidates,
        ]);
    }

    /** "Pick a shade" — greyscale logo, or the owner skipped the upload entirely. */
    public function chooseAccent(Request $request)
    {
        $data = $request->validate(['accent' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/']]);

        Setting::current()->update(['accent_color' => $data['accent']]);

        return response()->json(['ok' => true]);
    }

    /** Business-details step — writes the same `settings` columns ManageUpi does. */
    public function saveBusiness(Request $request)
    {
        $data = $request->validate([
            'address' => 'nullable|string|max:1000',
            'hours' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:50',
            'upi_id' => 'nullable|string|max:255',
            'upi_name' => 'nullable|string|max:255',
        ]);

        foreach ($data as $key => $value) {
            $data[$key] = trim((string) $value) ?: null;
        }

        Setting::current()->update($data);
        app(OnboardingState::class)->advance('business', 'done', 6);

        return response()->json(['ok' => true]);
    }

    /** Staff step: create a login + a readable, shareable password. */
    public function createStaff(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'role' => 'required|in:cashier,kitchen,waiter',
        ]);

        $base = Str::slug($data['name'], '') ?: 'staff';
        $base = mb_substr($base, 0, 20) ?: 'staff';
        $username = $base;
        $renamed = false;
        $n = 1;
        while (User::where('username', $username)->exists()) {
            $n++;
            $username = $base.$n;
            $renamed = true;
        }

        // 3 words (20 choices each) + a 4-digit number is about 72M combinations: out of
        // reach behind the login limiter, and still easy to read aloud.
        $password = self::PASSWORD_WORDS[array_rand(self::PASSWORD_WORDS)].'-'
            .self::PASSWORD_WORDS[array_rand(self::PASSWORD_WORDS)].'-'
            .self::PASSWORD_WORDS[array_rand(self::PASSWORD_WORDS)].'-'
            .random_int(1000, 9999);

        // The exists() check above is check-then-insert, not atomic — two concurrent
        // requests can both pass it for the same username and race to the unique
        // index. Retry with the next numeric suffix instead of 500ing.
        $user = null;
        for ($attempt = 0; $attempt < 5 && $user === null; $attempt++) {
            try {
                $user = User::create([
                    'name' => $data['name'],
                    'username' => $username,
                    'role' => $data['role'],
                    'password' => Hash::make($password),
                ]);
            } catch (UniqueConstraintViolationException $e) {
                $n++;
                $username = $base.$n;
                $renamed = true;
            }
        }

        abort_if($user === null, 500, 'Could not create a unique login — please try again.');

        app(OnboardingState::class)->advance('staff', 'done', 7);

        return response()->json([
            'username' => $username,
            'password' => $password,
            'renamed' => $renamed,
            'role' => $user->role,
            'login_url' => url('/login'),
        ]);
    }

    /** Generic step progress: {step, action: done|skip, current_step?}. */
    public function markStep(Request $request)
    {
        $data = $request->validate([
            'step' => 'nullable|string|in:menu,logo,business,staff',
            'action' => 'required|in:done,skip',
            'current_step' => 'nullable|integer|min:1|max:7',
        ]);

        app(OnboardingState::class)->advance($data['step'] ?? null, $data['action'], $data['current_step'] ?? null);

        return response()->json(['ok' => true]);
    }

    /** Step 7 — close the loop. */
    public function finish()
    {
        app(OnboardingState::class)->complete();

        return response()->json(['ok' => true]);
    }

    /** Dashboard checklist "Dismiss" — plain form POST from Blade, not the island. */
    public function dismiss(Request $request)
    {
        app(OnboardingState::class)->dismiss();

        if ($request->wantsJson()) {
            return response()->json(['ok' => true]);
        }

        return back();
    }
}
