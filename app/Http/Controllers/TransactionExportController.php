<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\TransactionExporter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Owner-facing export and print of transaction history.
 *
 * Routes rather than Filament action callbacks so both surfaces are plain HTTP:
 * testable without booting Livewire, openable in a new tab (which "print" has to
 * be), and bookmarkable for a day-end routine.
 *
 * Authorisation is `role:owner` on the route.
 */
class TransactionExportController extends Controller
{
    /**
     * Printing is capped because paper is. Beyond this an owner wants the CSV,
     * not a thermal roll; a silent truncation would be worse than saying so.
     */
    private const MAX_PRINT_ROWS = 500;

    public function download(Request $request, TransactionExporter $exporter): StreamedResponse
    {
        $format = $request->query('format') === 'json' ? 'json' : 'csv';

        $name = sprintf(
            'transactions-%s.%s',
            now(config('app.timezone'))->format('Y-m-d-Hi'),
            $format === 'json' ? 'jsonl' : 'csv',
        );

        return $exporter->stream($this->scope($request), $format, $name);
    }

    public function print(Request $request): View
    {
        $orders = $this->scope($request)
            ->with(['items', 'table', 'customer'])
            ->orderBy('id')
            ->limit(self::MAX_PRINT_ROWS + 1)
            ->get();

        $truncated = $orders->count() > self::MAX_PRINT_ROWS;

        return view('transactions-print', [
            'orders' => $orders->take(self::MAX_PRINT_ROWS),
            'truncated' => $truncated,
            'maxRows' => self::MAX_PRINT_ROWS,
            // The VALIDATED dates, not the raw query string — otherwise the
            // header prints back whatever junk was in the URL, which Blade
            // escapes but still renders as a nonsense date range on paper.
            'from' => $this->date($request->query('from')),
            'to' => $this->date($request->query('to')),
        ]);
    }

    /**
     * Which transactions the owner picked.
     *
     * `ids` is the rows they ticked; `from`/`to` is the range they filtered to.
     * Neither present means the whole history — the deliberate "export
     * everything" case, which streams and so has no row limit.
     */
    private function scope(Request $request): Builder
    {
        $query = Order::query();

        if ($ids = $this->ids($request)) {
            return $query->whereIn('id', $ids);
        }

        // Range filters on paid_at, matching how Reports and TodayStats define a
        // business day, so an exported "1–31 March" agrees with March's report.
        // Dates are IST wall-clock, consistent with how paid_at is stored.
        if ($from = $this->date($request->query('from'))) {
            $query->whereDate('paid_at', '>=', $from);
        }

        if ($to = $this->date($request->query('to'))) {
            $query->whereDate('paid_at', '<=', $to);
        }

        return $query;
    }

    /** Integer ids only, deduped and capped, so a hand-edited URL can't build a pathological IN (). */
    private function ids(Request $request): array
    {
        $raw = (string) $request->query('ids', '');

        if ($raw === '') {
            return [];
        }

        return collect(explode(',', $raw))
            ->map(fn ($v) => filter_var(trim($v), FILTER_VALIDATE_INT))
            ->filter(fn ($v) => $v !== false && $v > 0)
            ->unique()
            ->take(self::MAX_PRINT_ROWS)
            ->values()
            ->all();
    }

    /** Accepts Y-m-d only; anything else is ignored rather than throwing. */
    private function date(?string $value): ?string
    {
        return $value !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
            ? $value
            : null;
    }
}
