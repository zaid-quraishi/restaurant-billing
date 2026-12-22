@php($pct = $total ? round($done / $total * 100) : 0)
<div style="border-radius:16px;padding:20px 24px;background:#fff;border:1px solid #efe7dc;box-shadow:0 1px 3px rgba(28,23,20,.05),0 6px 16px -4px rgba(28,23,20,.08);">
    <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
        <div>
            <h2 style="font-family:'Playfair Display',Georgia,serif;font-size:18px;font-weight:800;margin:0;color:#1c1714;">Finish setting up</h2>
            <p style="margin:2px 0 0;font-size:13px;color:#78716c;">{{ $done }} of {{ $total }} done</p>
        </div>
        <div style="display:flex;align-items:center;gap:14px;">
            {{-- The owner's only way back into the wizard once they've left it (or dismissed
                 this card earlier and re-triggered it by returning here). /welcome resumes at
                 OnboardingState's current_step — no step param needed. --}}
            <a href="/welcome" style="display:inline-flex;align-items:center;gap:6px;border-radius:999px;padding:7px 14px;font-size:12.5px;font-weight:700;color:#fff;background:linear-gradient(90deg,#fb923c,#ef6c1a);text-decoration:none;white-space:nowrap;">
                Continue setup
            </a>
            <form method="POST" action="{{ route('onboarding.dismiss') }}" style="margin:0;">
                @csrf
                <button type="submit" style="background:none;border:none;color:#a8a29e;font-size:12px;font-weight:600;cursor:pointer;text-decoration:underline;">Dismiss</button>
            </form>
        </div>
    </div>
    <div style="height:6px;border-radius:999px;background:#f5efe6;margin-top:14px;overflow:hidden;">
        <div style="height:100%;border-radius:999px;background:linear-gradient(90deg,#fb923c,#ef6c1a);width:{{ $pct }}%;"></div>
    </div>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;margin-top:16px;">
        @foreach ($steps as $s)
            @php($isDone = $progress[$s['key']] ?? false)
            <a href="/welcome?step={{ $s['step'] }}"
                style="display:flex;align-items:center;gap:8px;padding:10px 12px;border-radius:10px;text-decoration:none;background:{{ $isDone ? '#f0fdf4' : '#fff7ed' }};">
                <span style="width:20px;height:20px;border-radius:999px;display:flex;align-items:center;justify-content:center;flex-shrink:0;font-size:12px;color:#fff;background:{{ $isDone ? '#059669' : '#fff' }};border:1.5px solid {{ $isDone ? '#059669' : '#fdba74' }};">
                    {{ $isDone ? '✓' : '' }}
                </span>
                <span style="font-size:13px;font-weight:600;color:{{ $isDone ? '#166534' : '#9a3412' }};">{{ $s['label'] }}</span>
            </a>
        @endforeach
    </div>
</div>
