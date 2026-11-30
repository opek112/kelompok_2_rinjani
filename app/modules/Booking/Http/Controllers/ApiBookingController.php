<?php

namespace Modules\Booking\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use LogicException;
use Modules\Booking\Models\Pemesanan;
use Modules\Identity\Models\User;
use Modules\Payment\Models\Pembayaran;
use Modules\Rental\Exceptions\StockConflictException;
use Modules\Rental\Models\PengembalianPeralatan;
use Modules\Rental\Support\Cart;
use Modules\Rental\Support\StokService;

class ApiBookingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'status' => ['sometimes', 'in:menunggu_pembayaran,dibayar,diambil,dikembalikan,dibatalkan'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator);
        }

        /** @var User $user */
        $user = $request->user();
        $filters = $validator->validated();
        $query = $this->bookingQuery();

        if ($user->peran !== 'admin') {
            $query->where('pelanggan_id', $user->id);
        }

        if (isset($filters['status'])) {
            $this->applyStatusFilter($query, $filters['status']);
        }

        $paginator = $query
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 15)
            ->appends($request->query());

        return response()->json([
            'success' => true,
            'message' => 'Riwayat pemesanan berhasil diambil.',
            'data' => $paginator->getCollection()
                ->map(fn (Pemesanan $pemesanan): array => $this->bookingData($pemesanan))
                ->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function store(Request $request, StokService $stok): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'tanggal_mulai' => ['required', 'date', 'after_or_equal:today'],
            'tanggal_selesai' => ['required', 'date', 'after_or_equal:tanggal_mulai'],
            'nik_ketua' => ['required', 'digits:16'],
            'telepon_ketua' => ['nullable', 'string', 'max:30'],
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*' => ['required', 'array:equipment_id,jumlah'],
            'items.*.equipment_id' => ['required', 'integer', 'distinct', 'exists:peralatan,id'],
            'items.*.jumlah' => ['required', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator);
        }

        /** @var User $customer */
        $customer = $request->user();
        $data = $validator->validated();
        $telepon = $data['telepon_ketua'] ?? $customer->no_telepon;

        if (blank($telepon)) {
            return $this->error('Lengkapi nomor telepon sebelum membuat pemesanan.', 422, [
                'telepon_ketua' => ['Nomor telepon wajib diisi jika belum tersedia pada profil.'],
            ]);
        }

        $jumlahDiminta = [];

        foreach ($data['items'] as $item) {
            $jumlahDiminta[(int) $item['equipment_id']] = (int) $item['jumlah'];
        }

        $mulai = CarbonImmutable::parse($data['tanggal_mulai'])->startOfDay();
        $selesai = CarbonImmutable::parse($data['tanggal_selesai'])->startOfDay();
        $totalHari = max(1, (int) $mulai->diffInDays($selesai) + 1);

        try {
            $pemesanan = DB::transaction(function () use ($customer, $data, $jumlahDiminta, $mulai, $selesai, $totalHari, $telepon, $stok): Pemesanan {
                $peralatan = $stok->kunciDanPeriksaStok(
                    $jumlahDiminta,
                    $mulai,
                    $selesai,
                );

                if ($peralatan->count() !== count($jumlahDiminta)) {
                    throw new HttpResponseException($this->error('Peralatan tidak ditemukan.', 404));
                }

                $peralatan->load('toko');

                foreach ($peralatan as $equipment) {
                    if ($equipment->toko?->status !== 'active' || ! $equipment->toko?->aktif) {
                        throw new HttpResponseException($this->error('Peralatan tidak ditemukan.', 404));
                    }
                }

                $subtotal = 0.0;
                $barisItems = [];

                foreach ($jumlahDiminta as $equipmentId => $jumlah) {
                    $equipment = $peralatan->get($equipmentId);
                    $subtotalItem = (float) $equipment->tarif_harian * $jumlah * $totalHari;
                    $subtotal += $subtotalItem;
                    $barisItems[] = [
                        'peralatan' => $equipment,
                        'jumlah' => $jumlah,
                        'subtotal' => $subtotalItem,
                    ];
                }

                $totalTagihan = $subtotal + Cart::BIAYA_LAYANAN;
                $pemesanan = Pemesanan::query()->create([
                    'kode_pemesanan' => 'TMP-'.Str::uuid(),
                    'pelanggan_id' => $customer->id,
                    'nama_ketua' => $customer->nama,
                    'email_ketua' => $customer->email,
                    'telepon_ketua' => $telepon,
                    'nik_ketua' => $data['nik_ketua'],
                    'tanggal_mulai' => $mulai->toDateString(),
                    'tanggal_selesai' => $selesai->toDateString(),
                    'total_hari' => $totalHari,
                    'total_tagihan' => $totalTagihan,
                    'status' => 'pending',
                ]);

                $kodePemesanan = 'RJN-'.now()->format('Y').'-'.str_pad((string) $pemesanan->id, 4, '0', STR_PAD_LEFT);
                $pemesanan->update(['kode_pemesanan' => $kodePemesanan]);

                foreach ($barisItems as $item) {
                    $pemesanan->items()->create([
                        'peralatan_id' => $item['peralatan']->id,
                        'jumlah' => $item['jumlah'],
                        'tarif_per_hari_snapshot' => $item['peralatan']->tarif_harian,
                        'subtotal' => $item['subtotal'],
                    ]);
                }

                Pembayaran::query()->create([
                    'pemesanan_id' => $pemesanan->id,
                    'referensi_pembayaran' => 'QRIS-'.$kodePemesanan,
                    'nominal' => $totalTagihan,
                    'status_pembayaran' => 'pending',
                    'kedaluwarsa_pada' => now()->addMinutes(15),
                ]);

                return $pemesanan->load(['items.peralatan', 'items.pengembalian', 'pembayaran', 'pelanggan']);
            });
        } catch (StockConflictException $exception) {
            $errors = [];

            foreach ($data['items'] as $index => $item) {
                $shortage = $exception->kekurangan[(int) $item['equipment_id']] ?? null;

                if ($shortage !== null) {
                    $errors["items.$index.jumlah"] = [
                        'Stok tersedia '.$shortage['tersedia'].' unit, diminta '.$shortage['diminta'].' unit.',
                    ];
                }
            }

            return $this->error($exception->getMessage(), 409, $errors);
        }

        return response()->json([
            'success' => true,
            'message' => 'Pemesanan berhasil dibuat.',
            'data' => $this->bookingData($pemesanan),
        ], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $query = $this->bookingQuery()->whereKey($id);

        if ($user->peran !== 'admin') {
            $query->where('pelanggan_id', $user->id);
        }

        $pemesanan = $query->first();

        if ($pemesanan === null) {
            return $this->error('Pemesanan tidak ditemukan.', 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Detail pemesanan berhasil diambil.',
            'data' => $this->bookingData($pemesanan),
        ]);
    }

    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'status' => ['required', 'in:dibayar,diambil,dikembalikan,dibatalkan'],
            'items' => ['sometimes', 'array', 'min:1'],
            'items.*' => ['required', 'array:item_pemesanan_id,baik,rusak,hilang,catatan,denda'],
            'items.*.item_pemesanan_id' => ['required', 'integer', 'distinct'],
            'items.*.baik' => ['required', 'integer', 'min:0', 'max:999'],
            'items.*.rusak' => ['required', 'integer', 'min:0', 'max:999'],
            'items.*.hilang' => ['required', 'integer', 'min:0', 'max:999'],
            'items.*.catatan' => ['nullable', 'string', 'max:300'],
            'items.*.denda' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'catatan_pengembalian' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator);
        }

        $data = $validator->validated();
        $statusTujuan = $data['status'];

        if (isset($data['items']) && $statusTujuan !== 'dikembalikan') {
            return $this->error('Detail item hanya dapat dikirim saat pengembalian.', 422, [
                'items' => ['Detail item hanya dapat dikirim saat status dikembalikan.'],
            ]);
        }

        $konflik = null;
        $pemesanan = DB::transaction(function () use ($id, $statusTujuan, $data, &$konflik): ?Pemesanan {
            $pemesanan = Pemesanan::query()
                ->whereKey($id)
                ->lockForUpdate()
                ->first();

            if ($pemesanan === null) {
                return null;
            }

            if ($this->statusApi($pemesanan) === $statusTujuan) {
                return $pemesanan->load(['items.peralatan', 'items.pengembalian', 'pembayaran', 'pelanggan']);
            }

            $pembayaran = $pemesanan->pembayaran()->lockForUpdate()->first();

            if ($statusTujuan === 'dibayar') {
                if (
                    $pemesanan->status !== 'pending'
                    || $pembayaran === null
                    || $pembayaran->status_pembayaran !== 'pending'
                    || ($pembayaran->kedaluwarsa_pada !== null && $pembayaran->kedaluwarsa_pada->isPast())
                ) {
                    $konflik = 'Pemesanan tidak dapat ditandai dibayar pada status saat ini.';

                    return $pemesanan;
                }

                $pembayaran->update([
                    'status_pembayaran' => 'settlement',
                    'dibayar_pada' => now(),
                ]);
                $pemesanan->update(['status' => 'paid']);
            } elseif ($statusTujuan === 'diambil') {
                if ($pemesanan->status !== 'paid' || $pemesanan->waktu_serah_terima !== null) {
                    $konflik = 'Hanya pesanan lunas yang belum diserahkan dapat ditandai diambil.';

                    return $pemesanan;
                }

                $pemesanan->update(['waktu_serah_terima' => now()]);
            } elseif ($statusTujuan === 'dikembalikan') {
                if ($pemesanan->status !== 'paid' || $pemesanan->waktu_serah_terima === null) {
                    $konflik = 'Pesanan harus berstatus diambil sebelum ditandai dikembalikan.';

                    return $pemesanan;
                }

                $itemsPemesanan = $pemesanan->items()
                    ->lockForUpdate()
                    ->get();
                $detailPengembalian = collect($data['items'] ?? [])
                    ->keyBy('item_pemesanan_id');

                if ($detailPengembalian->isNotEmpty()) {
                    $idItemPemesanan = $itemsPemesanan->modelKeys();
                    $idDetailPengembalian = $detailPengembalian
                        ->keys()
                        ->map(fn (string|int $itemId): int => (int) $itemId)
                        ->sort()
                        ->values()
                        ->all();
                    sort($idItemPemesanan);

                    if ($idDetailPengembalian !== $idItemPemesanan) {
                        throw new HttpResponseException($this->error(
                            'Detail pengembalian harus mencakup setiap item dalam pemesanan.',
                            422,
                            ['items' => ['Kirim tepat satu detail untuk setiap item pemesanan.']],
                        ));
                    }
                }

                $totalDenda = 0.0;

                foreach ($itemsPemesanan as $itemPemesanan) {
                    $detail = $detailPengembalian->get($itemPemesanan->id, [
                        'baik' => (int) $itemPemesanan->jumlah,
                        'rusak' => 0,
                        'hilang' => 0,
                        'catatan' => null,
                        'denda' => 0,
                    ]);
                    $jumlahKembali = (int) $detail['baik']
                        + (int) $detail['rusak']
                        + (int) $detail['hilang'];

                    if ($jumlahKembali !== (int) $itemPemesanan->jumlah) {
                        throw new HttpResponseException($this->error(
                            'Jumlah kondisi pengembalian harus sama dengan jumlah yang disewa.',
                            422,
                            ['items' => ['Jumlah baik, rusak, dan hilang harus sama dengan jumlah item yang disewa.']],
                        ));
                    }

                    $denda = (float) ($detail['denda'] ?? 0);
                    $totalDenda += $denda;

                    PengembalianPeralatan::query()->updateOrCreate(
                        ['item_pemesanan_id' => $itemPemesanan->id],
                        [
                            'jumlah_baik' => (int) $detail['baik'],
                            'jumlah_rusak' => (int) $detail['rusak'],
                            'jumlah_hilang' => (int) $detail['hilang'],
                            'catatan' => $detail['catatan'] ?? null,
                            'denda' => $denda,
                        ],
                    );
                }

                $pemesanan->update([
                    'status' => 'completed',
                    'waktu_pengembalian' => now(),
                    'catatan_pengembalian' => $data['catatan_pengembalian'] ?? null,
                    'denda_total' => $totalDenda,
                ]);
            } elseif ($statusTujuan === 'dibatalkan') {
                if ($pemesanan->status !== 'pending') {
                    $konflik = 'Hanya pesanan yang menunggu pembayaran dapat dibatalkan.';

                    return $pemesanan;
                }

                $pemesanan->update(['status' => 'cancelled']);

                if ($pembayaran?->status_pembayaran === 'pending') {
                    $pembayaran->update(['status_pembayaran' => 'expire']);
                }
            }

            return $pemesanan->load(['items.peralatan', 'items.pengembalian', 'pembayaran', 'pelanggan']);
        });

        if ($pemesanan === null) {
            return $this->error('Pemesanan tidak ditemukan.', 404);
        }

        if ($konflik !== null) {
            return $this->error($konflik, 409, ['status' => [$konflik]]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Status pemesanan berhasil diperbarui.',
            'data' => $this->bookingData($pemesanan),
        ]);
    }

    private function bookingQuery(): Builder
    {
        return Pemesanan::query()
            ->with([
                'pelanggan:id,nama,email',
                'items.peralatan:id,nama',
                'items.pengembalian',
                'pembayaran',
            ]);
    }

    private function applyStatusFilter(Builder $query, string $status): void
    {
        match ($status) {
            'menunggu_pembayaran' => $query->where('status', 'pending'),
            'dibayar' => $query->where('status', 'paid')->whereNull('waktu_serah_terima'),
            'diambil' => $query->where('status', 'paid')->whereNotNull('waktu_serah_terima'),
            'dikembalikan' => $query->where('status', 'completed'),
            'dibatalkan' => $query->whereIn('status', ['cancelled', 'expired']),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function bookingData(Pemesanan $pemesanan): array
    {
        return [
            'id' => $pemesanan->id,
            'kode_pemesanan' => $pemesanan->kode_pemesanan,
            'status' => $this->statusApi($pemesanan),
            'tanggal_mulai' => $pemesanan->tanggal_mulai->toDateString(),
            'tanggal_selesai' => $pemesanan->tanggal_selesai->toDateString(),
            'total_hari' => $pemesanan->total_hari,
            'total_harga' => (float) $pemesanan->total_tagihan,
            'waktu_serah_terima' => $pemesanan->waktu_serah_terima?->toISOString(),
            'waktu_pengembalian' => $pemesanan->waktu_pengembalian?->toISOString(),
            'catatan_pengembalian' => $pemesanan->catatan_pengembalian,
            'denda_total' => (float) $pemesanan->denda_total,
            'items' => $pemesanan->items
                ->map(fn ($item): array => [
                    'item_pemesanan_id' => $item->id,
                    'equipment_id' => $item->peralatan_id,
                    'nama' => $item->peralatan?->nama,
                    'jumlah' => (int) $item->jumlah,
                    'harga_satuan' => (float) $item->tarif_per_hari_snapshot,
                    'subtotal' => (float) $item->subtotal,
                    'pengembalian' => $item->pengembalian === null ? null : [
                        'jumlah_baik' => $item->pengembalian->jumlah_baik,
                        'jumlah_rusak' => $item->pengembalian->jumlah_rusak,
                        'jumlah_hilang' => $item->pengembalian->jumlah_hilang,
                        'catatan' => $item->pengembalian->catatan,
                        'denda' => (float) $item->pengembalian->denda,
                    ],
                ])
                ->values(),
            'pembayaran' => [
                'status' => $pemesanan->pembayaran?->status_pembayaran,
                'kedaluwarsa_pada' => $pemesanan->pembayaran?->kedaluwarsa_pada?->toISOString(),
                'dibayar_pada' => $pemesanan->pembayaran?->dibayar_pada?->toISOString(),
            ],
            'created_at' => $pemesanan->created_at?->toISOString(),
        ];
    }

    private function statusApi(Pemesanan $pemesanan): string
    {
        return match ($pemesanan->status) {
            'pending' => 'menunggu_pembayaran',
            'paid' => $pemesanan->waktu_serah_terima === null ? 'dibayar' : 'diambil',
            'completed' => 'dikembalikan',
            'cancelled', 'expired' => 'dibatalkan',
            default => throw new LogicException('Status pemesanan tidak dikenali.'),
        };
    }

    private function validationError(ValidatorContract $validator): JsonResponse
    {
        return $this->error('Validasi gagal.', 422, $validator->errors()->toArray());
    }

    private function error(string $message, int $status, array|object $errors = []): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => $errors === [] ? (object) [] : $errors,
        ], $status);
    }
}
