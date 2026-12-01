<?php

namespace App\Http\Controllers;

use App\Support\PdfReport;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** Laporan pemilik. Hanya transaksi berstatus completed yang dihitung sebagai penjualan. */
class OwnerController extends Controller
{
    private function sales()
    {
        return DB::table('transactions')->where('status', 'completed');
    }

    public function dashboard(): View
    {
        $today = (int) $this->sales()->whereDate('transaction_date', today())->sum('total');
        $yesterday = (int) $this->sales()->whereDate('transaction_date', today()->subDay())->sum('total');
        $monthQ = $this->sales()->whereBetween('transaction_date', [now()->startOfMonth(), now()->endOfDay()]);

        $stats = [
            'today' => $today,
            'today_delta' => $yesterday > 0 ? sprintf('%+d%% dari kemarin', round(($today - $yesterday) / $yesterday * 100)) : null,
            'month' => (int) (clone $monthQ)->sum('total'),
            'count' => (clone $monthQ)->count(),
        ];

        $perDay = $this->sales()
            ->whereDate('transaction_date', '>=', today()->subDays(13))
            ->selectRaw('transaction_date::date as d, sum(total) as t')->groupBy('d')->pluck('t', 'd');
        $labels = [];
        $data = [];
        for ($i = 13; $i >= 0; $i--) {
            $d = today()->subDays($i);
            $labels[] = $d->translatedFormat('D d');
            $data[] = (int) ($perDay[$d->toDateString()] ?? 0);
        }
        $chart = compact('labels', 'data');

        $top = DB::table('transaction_details as d')
            ->join('transactions as t', 't.id', '=', 'd.transaction_id')
            ->join('menus as m', 'm.id', '=', 'd.menu_id')
            ->where('t.status', 'completed')
            ->whereBetween('t.transaction_date', [now()->startOfMonth(), now()->endOfDay()])
            ->groupBy('m.id', 'm.name')->orderByDesc(DB::raw('sum(d.qty)'))->limit(5)
            ->get(['m.name', DB::raw('sum(d.qty)::int as sold')]);

        $critical = DB::table('v_ingredient_stock')->where('stock_status', '!=', 'aman')->orderBy('stock_qty')->get();

        return view('owner.dashboard', [
            'stats' => $stats, 'chart' => $chart, 'top' => $top, 'critical' => $critical,
            'orders' => $this->orderSummary(), 'margins' => $this->menuMargins(), 'stock' => $this->stockSummary(),
        ]);
    }

    /** Ringkasan status pesanan hari ini: belum dibayar, tahap dapur/pelayan (hanya yang sudah dibayar), dan batal. */
    private function orderSummary(): array
    {
        $r = DB::table('transactions')->whereDate('transaction_date', today())->selectRaw("
            count(*) filter (where status = 'pending') as unpaid,
            count(*) filter (where status = 'completed' and order_status = 'waiting') as waiting,
            count(*) filter (where status = 'completed' and order_status = 'preparing') as preparing,
            count(*) filter (where status = 'completed' and order_status = 'ready') as ready,
            count(*) filter (where status = 'completed' and order_status = 'served') as served,
            count(*) filter (where status = 'cancelled') as cancelled,
            count(*) as total
        ")->first();

        return array_map('intval', (array) $r);
    }

    /** Margin per menu aktif dari view v_menu_hpp (harga jual - HPP resep), margin terendah di atas. */
    private function menuMargins()
    {
        return DB::table('v_menu_hpp as h')
            ->join('menus as m', 'm.id', '=', 'h.menu_id')
            ->where('m.status', 'active')
            ->orderByRaw('h.margin_persen asc nulls last')->orderBy('h.name')
            ->get(['h.menu_id', 'h.name', 'h.price', 'h.jumlah_bahan', 'h.hpp', 'h.margin', 'h.margin_persen']);
    }

    /** Hitungan bahan per status dari view v_ingredient_stock. */
    private function stockSummary(): array
    {
        $c = DB::table('v_ingredient_stock')->selectRaw('stock_status, count(*) as n')->groupBy('stock_status')->pluck('n', 'stock_status');

        return [
            'aman' => (int) ($c['aman'] ?? 0), 'menipis' => (int) ($c['menipis'] ?? 0),
            'habis' => (int) ($c['habis'] ?? 0), 'total' => (int) $c->sum(),
        ];
    }

    /** Rentang tanggal dari query ?from=&to= (default 7 hari terakhir). */
    private function range(Request $r): array
    {
        $v = $r->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']]);
        $to = Carbon::parse($v['to'] ?? today());
        $from = Carbon::parse($v['from'] ?? today()->subDays(6));
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }

        return [$from->startOfDay(), $to->endOfDay()];
    }

    public function sales_report(Request $request): View|Response
    {
        [$from, $to] = $this->range($request);

        $days = $this->sales()->whereBetween('transaction_date', [$from, $to])
            ->selectRaw('transaction_date::date as date, count(*) as count, coalesce(sum(discount_amount),0) as discount, coalesce(sum(total),0) as total')
            ->groupBy('date')->orderBy('date')->get();

        $items = DB::table('transaction_details as d')
            ->join('transactions as t', 't.id', '=', 'd.transaction_id')
            ->where('t.status', 'completed')->whereBetween('t.transaction_date', [$from, $to])
            ->selectRaw('t.transaction_date::date as date, sum(d.qty)::int as items')->groupBy('date')->pluck('items', 'date');

        $rows = $days->map(function ($r) use ($items) {
            $r->items = (int) ($items[$r->date] ?? 0);
            $r->date = Carbon::parse($r->date)->translatedFormat('D, d M Y');
            $r->total = (int) $r->total;
            $r->discount = (int) $r->discount;

            return $r;
        });

        $sum = ['total' => (int) $rows->sum('total'), 'count' => (int) $rows->sum('count'), 'discount' => (int) $rows->sum('discount')];
        $sum['avg'] = $sum['count'] ? intdiv($sum['total'], $sum['count']) : 0;

        if ($mode = $this->exportMode($request)) {
            return $this->exportOutput($mode, $this->buildSales($rows, $sum, $from, $to), 'laporan-penjualan', 'owner.sales', 'Laporan Penjualan', $from, $to);
        }

        return view('owner.report-sales', ['rows' => $rows, 'sum' => $sum, 'from' => $from->toDateString(), 'to' => $to->toDateString()]);
    }

    /** Laba kotor = penjualan bersih (setelah diskon) - HPP (qty x biaya bahan per resep, dari view v_menu_hpp). */
    public function profit_report(Request $request): View|Response
    {
        [$from, $to] = $this->range($request);

        $rows = DB::table('transaction_details as d')
            ->join('transactions as t', 't.id', '=', 'd.transaction_id')
            ->join('menus as m', 'm.id', '=', 'd.menu_id')
            ->leftJoin('v_menu_hpp as h', 'h.menu_id', '=', 'm.id')
            ->where('t.status', 'completed')
            ->whereBetween('t.transaction_date', [$from, $to])
            ->groupBy('m.id', 'm.name')
            ->orderByDesc(DB::raw('sum(d.subtotal)'))
            ->get(['m.name', DB::raw('sum(d.qty)::int as qty'), DB::raw('sum(d.subtotal) as revenue'), DB::raw('sum(d.qty) * coalesce(max(h.hpp),0) as cogs')]);

        $pl = [
            'gross' => (int) $rows->sum('revenue'),
            'discount' => (int) $this->sales()->whereBetween('transaction_date', [$from, $to])->sum('discount_amount'),
            'cogs' => (int) $rows->sum('cogs'),
        ];

        if ($mode = $this->exportMode($request)) {
            return $this->exportOutput($mode, $this->buildProfit($rows, $pl, $from, $to), 'laporan-laba-kotor', 'owner.profit', 'Laporan Laba Kotor', $from, $to);
        }

        return view('owner.report-profit', [
            'rows' => $rows,
            'pl' => $pl,
            'from' => $from->toDateString(), 'to' => $to->toDateString(),
        ]);
    }

    public function stock_report(Request $request): View|Response
    {
        [$from, $to] = $this->range($request);

        $moves = DB::table('stock_movements')->whereBetween('created_at', [$from, $to])
            ->selectRaw("ingredient_id, sum(case when type='in' then qty else 0 end) as qin, sum(case when type='out' then qty else 0 end) as qout")
            ->groupBy('ingredient_id')->get()->keyBy('ingredient_id');

        $rows = DB::table('v_ingredient_stock')->orderBy('name')->get()->map(function ($i) use ($moves) {
            $i->in = (float) ($moves[$i->id]->qin ?? 0);
            $i->out = (float) ($moves[$i->id]->qout ?? 0);

            return $i;
        });

        if ($mode = $this->exportMode($request)) {
            return $this->exportOutput($mode, $this->buildStock($rows, $from, $to), 'laporan-stok', 'owner.stock', 'Laporan Stok', $from, $to);
        }

        return view('owner.report-stock', ['rows' => $rows, 'from' => $from->toDateString(), 'to' => $to->toDateString()]);
    }

    // ---------- Cetak PDF (pratinjau + unduh) untuk tombol "Cetak" ----------

    /** 'preview' (halaman pratinjau), 'view' (PDF inline untuk pratinjau) atau 'pdf' (unduh); null = tampilan laporan biasa. */
    private function exportMode(Request $request): ?string
    {
        $m = $request->query('export');

        return in_array($m, ['preview', 'view', 'pdf'], true) ? $m : null;
    }

    private function exportOutput(string $mode, PdfReport $pdf, string $name, string $route, string $title, Carbon $from, Carbon $to): View|Response
    {
        $file = sprintf('%s_%s_%s.pdf', $name, $from->toDateString(), $to->toDateString());
        $query = ['from' => $from->toDateString(), 'to' => $to->toDateString()];

        if ($mode === 'preview') {
            return view('owner.report-preview', [
                'title' => $title, 'file' => $file,
                'backUrl' => route($route, $query),
                'pdfUrl' => route($route, $query + ['export' => 'view']),
                'downloadUrl' => route($route, $query + ['export' => 'pdf']),
            ]);
        }

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($mode === 'pdf' ? 'attachment' : 'inline').'; filename="'.$file.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function money(int|float $n): string
    {
        return 'Rp '.number_format($n, 0, ',', '.');
    }

    private function pdfMeta(Carbon $from, Carbon $to): array
    {
        return [
            'Periode: '.$from->translatedFormat('d M Y').' s/d '.$to->translatedFormat('d M Y'),
            'Dicetak: '.now()->translatedFormat('d M Y, H:i'),
        ];
    }

    private function buildSales($rows, array $sum, Carbon $from, Carbon $to): PdfReport
    {
        $pdf = new PdfReport('Laporan Penjualan per Hari', $this->pdfMeta($from, $to));

        if ($rows->isEmpty()) {
            $pdf->empty('Tidak ada penjualan lunas pada rentang ini.');

            return $pdf;
        }

        $pdf->table(
            [['Tanggal', 2.4, 'l'], ['Transaksi', 1.2, 'r'], ['Item terjual', 1.3, 'r'], ['Diskon (Rp)', 1.5, 'r'], ['Penjualan bersih (Rp)', 2.0, 'r']],
            $rows->map(fn ($r) => [
                $r->date,
                number_format($r->count, 0, ',', '.'),
                number_format($r->items, 0, ',', '.'),
                $r->discount ? number_format($r->discount, 0, ',', '.') : '-',
                number_format($r->total, 0, ',', '.'),
            ])->all(),
            ['Total', number_format($sum['count'], 0, ',', '.'), number_format($rows->sum('items'), 0, ',', '.'), number_format($sum['discount'], 0, ',', '.'), number_format($sum['total'], 0, ',', '.')],
        );

        return $pdf;
    }

    private function buildProfit($rows, array $pl, Carbon $from, Carbon $to): PdfReport
    {
        $net = $pl['gross'] - $pl['discount'];
        $profit = $net - $pl['cogs'];
        $margin = $net > 0 ? round($profit / $net * 100, 1) : 0;

        $pdf = new PdfReport('Laporan Laba Kotor', $this->pdfMeta($from, $to));

        if ($rows->isEmpty()) {
            $pdf->empty('Tidak ada penjualan lunas pada rentang ini.');

            return $pdf;
        }

        $pdf->table(
            [['Menu', 3.2, 'l'], ['Terjual', 1.1, 'r'], ['Penjualan kotor (Rp)', 1.8, 'r'], ['HPP (Rp)', 1.5, 'r'], ['Margin (Rp)', 1.6, 'r']],
            $rows->map(fn ($r) => [
                $r->name,
                number_format($r->qty, 0, ',', '.'),
                number_format($r->revenue, 0, ',', '.'),
                number_format($r->cogs, 0, ',', '.'),
                number_format($r->revenue - $r->cogs, 0, ',', '.'),
            ])->all(),
            ['Total', number_format($rows->sum('qty'), 0, ',', '.'), number_format($rows->sum('revenue'), 0, ',', '.'), number_format($rows->sum('cogs'), 0, ',', '.'), number_format($rows->sum('revenue') - $rows->sum('cogs'), 0, ',', '.')],
        );

        $pdf->heading('Ringkasan laba kotor');
        $pdf->keyValue([
            ['Penjualan kotor', $this->money($pl['gross'])],
            ['Diskon diberikan', '- '.$this->money($pl['discount'])],
            ['Penjualan bersih', $this->money($net)],
            ['HPP (biaya bahan)', '- '.$this->money($pl['cogs'])],
            ['Laba kotor', $this->money($profit), true],
            ['Margin laba kotor', number_format($margin, 1, ',', '.').'%'],
        ]);

        return $pdf;
    }

    private function buildStock($rows, Carbon $from, Carbon $to): PdfReport
    {
        $fmt = fn ($n) => rtrim(rtrim(number_format($n, 2, ',', '.'), '0'), ',');

        $pdf = new PdfReport('Laporan Stok', $this->pdfMeta($from, $to));

        if ($rows->isEmpty()) {
            $pdf->empty('Belum ada bahan baku.');

            return $pdf;
        }

        $pdf->table(
            [['Bahan', 3.0, 'l'], ['Masuk', 1.5, 'r'], ['Keluar', 1.5, 'r'], ['Stok akhir', 1.8, 'r'], ['Minimum', 1.5, 'r'], ['Status', 1.3, 'c']],
            $rows->map(fn ($r) => [
                $r->name,
                $fmt($r->in).' '.$r->unit,
                $fmt($r->out).' '.$r->unit,
                $fmt($r->stock_qty).' '.$r->unit,
                $fmt($r->min_stock).' '.$r->unit,
                ucfirst($r->stock_status),
            ])->all(),
        );

        return $pdf;
    }
}
