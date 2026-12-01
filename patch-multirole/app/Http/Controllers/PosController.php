<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use App\Services\StockService;
use App\Support\DbMessage;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Kasir. Alur: simpan pesanan (pending) -> bayar (completed) -> dapur menyiapkan -> struk.
 * Total transaksi diisi trigger database dari transaction_details.
 */
class PosController extends Controller
{
    public function __construct(private StockService $stock)
    {
    }

    /** Ringkasan shift: transaksi lunas hari ini milik kasir yang login (view v_transaction_history). */
    public function dashboard(): View
    {
        $paidToday = fn () => DB::table('v_transaction_history')
            ->where('status', Transaction::STATUS_PAID)
            ->whereDate('tanggal', today())
            ->where('user_id', Auth::id());

        $stats = [
            'count' => $paidToday()->count(),
            'revenue' => (int) $paidToday()->sum('total'),
            'cash' => (int) $paidToday()->where('payment_method', 'cash')->sum('total'),
            'cashless' => (int) $paidToday()->where('payment_method', 'qris')->sum('total'),
        ];

        $recent = $paidToday()->orderByDesc('tanggal')->orderByDesc('id')->limit(5)->get()
            ->map(fn ($t) => $this->row($t));

        $pending = DB::table('v_transaction_history')->where('status', Transaction::STATUS_PENDING)
            ->whereDate('tanggal', today())->count();

        return view('kasir.dashboard', compact('stats', 'recent', 'pending'));
    }

    public function history(Request $request): View
    {
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? today()->toDateString();

        $transactions = DB::table('v_transaction_history')
            ->whereDate('tanggal', $date)
            ->orderByDesc('id')
            ->get()
            ->map(fn ($t) => $this->row($t));

        return view('kasir.history', compact('transactions', 'date'));
    }

    /** Baris view v_transaction_history -> bentuk yang dipakai tampilan kasir. */
    private function row(object $t): object
    {
        return (object) [
            'id' => $t->id,
            'number' => $t->nomor,
            'time' => Carbon::parse($t->tanggal)->format('H:i'),
            'place' => $t->order_type === Transaction::TYPE_TAKEAWAY ? 'Bawa pulang' : $t->table_no,
            'items' => $t->item,
            'method' => Transaction::METHOD_LABEL[$t->payment_method] ?? '-',
            'total' => (int) $t->total,
            'status' => $t->status,
            'order_status' => $t->order_status,
        ];
    }

    public function index(): View
    {
        $categories = DB::table('categories')->orderBy('id')->get();

        $availability = $this->stock->availability();
        $menus = DB::table('menus')->where('status', 'active')->orderBy('category_id')->orderBy('name')->get();
        foreach ($menus as $menu) {
            $a = $availability[(int) $menu->id] ?? ['available' => true, 'portions' => null];
            $menu->available = $a['available'];
            $menu->portions = $a['portions'];
        }

        return view('kasir.pos', compact('categories', 'menus'));
    }

    /** Simpan pesanan berstatus pending. Harga selalu diambil dari database. */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.menu_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:99'],
            'order_type' => ['required', 'in:dine_in,takeaway'],
            'table_no' => ['required_if:order_type,dine_in', 'nullable', 'string', 'max:10'],
        ], [
            'order_type.required' => 'Pilih jenis pesanan: makan di tempat atau bawa pulang.',
            'table_no.required_if' => 'Nomor meja wajib diisi untuk pesanan makan di tempat.',
        ]);

        $isDineIn = $data['order_type'] === Transaction::TYPE_DINE_IN;
        $tableNo = $isDineIn ? trim((string) $data['table_no']) : null;   // bawa pulang: tanpa meja

        $qtyByMenu = collect($data['items'])->groupBy('menu_id')->map(fn ($rows) => (int) $rows->sum('qty'));
        $items = $qtyByMenu->map(fn ($qty, $menuId) => ['menu_id' => (int) $menuId, 'qty' => (int) $qty])->values()->all();

        // Menu aktif, jumlah, dan stok bahan diperiksa di dalam prosedur sp_create_order (satu transaksi:
        // header + rincian tersimpan semua atau batal semua). Harga diambil trigger dari tabel menus.
        try {
            $created = DB::transaction(fn () => DB::selectOne(
                'CALL sp_create_order(?::integer, ?::text, ?::text, ?::jsonb, NULL::integer)',
                [Auth::id(), $data['order_type'], $tableNo, json_encode($items)]
            ));
        } catch (QueryException $e) {
            throw ValidationException::withMessages(['items' => DbMessage::from($e, 'Pesanan gagal disimpan.')]);
        }

        $transaction = Transaction::findOrFail($created->p_trx_id);

        return redirect()->route('kasir.orders.pay', $transaction)
            ->with('success', "Pesanan {$transaction->number} tersimpan. Lanjut ke pembayaran.");
    }

    public function showPayment(Transaction $transaction): View|RedirectResponse
    {
        if ($transaction->status === Transaction::STATUS_PAID) {
            return redirect()->route('kasir.orders.receipt', $transaction);
        }
        if ($transaction->status === Transaction::STATUS_VOID) {
            return redirect()->route('kasir.pos')->withErrors(['order' => 'Pesanan ini sudah dibatalkan.']);
        }

        $transaction->load('details.menu');

        return view('kasir.pay', compact('transaction'));
    }

    /**
     * pending -> completed lewat prosedur sp_pay_order. Diskon (jika ada) disimpan lebih dulu: trigger menghitung
     * ulang total. Baris dikunci (FOR UPDATE) dan status dicek, sehingga tidak bisa bayar dua kali.
     */
    public function pay(Request $request, Transaction $transaction): RedirectResponse
    {
        $data = $request->validate([
            'payment_method' => ['required', 'in:cash,qris'],
            'paid' => ['nullable', 'integer', 'min:0'],
            'discount_type' => ['nullable', 'in:none,percent,amount'],
            'discount_value' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ]);

        $type = $data['discount_type'] ?? 'none';
        $value = $type === 'none' ? 0 : (float) ($data['discount_value'] ?? 0);
        if ($type === 'percent' && $value > 100) {
            throw ValidationException::withMessages(['discount_value' => 'Diskon persen maksimal 100.']);
        }

        // Diskon + pembayaran dijalankan prosedur sp_pay_order dalam satu transaksi; bila uang tunai kurang,
        // prosedur memicu RAISE EXCEPTION sehingga diskon yang baru disimpan ikut dibatalkan.
        $isCash = $data['payment_method'] === 'cash';
        try {
            $result = DB::transaction(fn () => DB::selectOne(
                'CALL sp_pay_order(?::integer, ?::text, ?::integer, ?::text, ?::numeric, ?::numeric, NULL::numeric)',
                [$transaction->id, $data['payment_method'], Auth::id(), $type, $value, $isCash ? (int) ($data['paid'] ?? 0) : null]
            ));
        } catch (QueryException $e) {
            $message = DbMessage::from($e, 'Pembayaran gagal diproses.');
            $field = str_contains($message, 'Uang diterima') ? 'paid' : (str_contains($message, 'Diskon') ? 'discount_value' : 'order');
            throw ValidationException::withMessages([$field => $message]);
        }

        $total = (int) $result->p_total;
        $paid = $isCash ? (int) ($data['paid'] ?? 0) : $total;

        // Uang diterima/kembalian tidak disimpan di database, hanya ditampilkan di struk pertama.
        return redirect()->route('kasir.orders.receipt', $transaction)
            ->with('success', 'Pembayaran berhasil.')
            ->with('paid', $paid);
    }

    /** Batalkan lewat prosedur sp_cancel_order; aturan akhir (belum siap/diantar) dijaga trigger fn_guard_cancel. */
    public function void(Transaction $transaction): RedirectResponse
    {
        try {
            DB::transaction(fn () => DB::statement('CALL sp_cancel_order(?::integer, ?::integer, ?::text)', [$transaction->id, Auth::id(), 'Dibatalkan kasir']));
        } catch (QueryException $e) {
            throw ValidationException::withMessages([
                'order' => str_contains($e->getMessage(), 'sudah dibatalkan')
                    ? 'Pesanan ini sudah dibatalkan.'
                    : 'Pesanan sudah dikonfirmasi siap oleh dapur atau sudah diantar, tidak dapat dibatalkan.',
            ]);
        }

        return redirect()->route('kasir.pos')->with('success', "Pesanan {$transaction->number} dibatalkan.");
    }

    public function receipt(Transaction $transaction): View|RedirectResponse
    {
        if ($transaction->status === Transaction::STATUS_PENDING) {
            return redirect()->route('kasir.orders.pay', $transaction);
        }
        if ($transaction->status === Transaction::STATUS_VOID) {
            return redirect()->route('kasir.pos')->withErrors(['order' => 'Pesanan ini sudah dibatalkan, tidak ada struk.']);
        }

        $transaction->load('details.menu', 'user:id,name');
        $total = (int) $transaction->total;
        $paid = session('paid');

        $trx = (object) [
            'number' => $transaction->number,
            'date' => $transaction->transaction_date?->format('d/m/Y H:i'),
            'cashier' => $transaction->user->name ?? '-',
            'table' => $transaction->table_no,
            'type' => Transaction::TYPE_LABEL[$transaction->order_type] ?? '-',
            'items' => $transaction->details->map(function ($d) {
                return (object) [
                    'name' => $d->menu->name ?? 'Menu dihapus',
                    'qty' => $d->qty,
                    'price' => $d->qty ? intdiv((int) $d->subtotal, $d->qty) : 0,
                    'subtotal' => (int) $d->subtotal,
                ];
            }),
            'subtotal' => (int) $transaction->subtotal,
            'discount' => (int) $transaction->discount_amount,
            'discount_label' => match ($transaction->discount_type) {
                'percent' => 'Diskon '.($transaction->discount_value + 0).'%',
                'amount' => 'Diskon',
                default => null,
            },
            'total' => $total,
            'method' => $transaction->method_label,
            'paid' => $paid,
            'change' => $paid !== null ? max(0, $paid - $total) : null,
        ];

        return view('kasir.receipt', compact('trx'));
    }
}
