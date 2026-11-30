<?php

namespace Modules\Rental\Support;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Modules\Booking\Models\ItemPemesanan;
use Modules\Booking\Models\Pemesanan;
use Modules\Rental\Exceptions\StockConflictException;
use Modules\Rental\Models\Peralatan;

/**
 * FR-REN-03 — perhitungan stok tersedia pada rentang tanggal tertentu.
 *
 * jumlah_stok dikurangi total jumlah pada pesanan beririsan yang berstatus
 * paid, atau pending yang belum melewati batas kedaluwarsa pembayaran.
 */
class StokService
{
    public function sisaStok(int $idPeralatan, CarbonInterface|string $mulai, CarbonInterface|string $selesai): int
    {
        $jumlahStok = (int) Peralatan::query()->whereKey($idPeralatan)->value('jumlah_stok');

        return max(0, $jumlahStok - $this->terpakai($idPeralatan, $mulai, $selesai));
    }

    public function terpakai(int $idPeralatan, CarbonInterface|string $mulai, CarbonInterface|string $selesai): int
    {
        return (int) ItemPemesanan::query()
            ->where('peralatan_id', $idPeralatan)
            ->whereHas('pemesanan', fn (Builder $query) => $this->pesananAktif($query, $mulai, $selesai))
            ->sum('jumlah');
    }

    public function maksimumTerpakai(int $idPeralatan): int
    {
        $query = Pemesanan::query()
            ->whereDate('tanggal_selesai', '>=', today())
            ->whereHas('items', fn (Builder $items) => $items->where('peralatan_id', $idPeralatan));
        $this->pesananBerstatusAktif($query);

        $pemesanan = $query
            ->with(['items' => fn (HasMany $items) => $items
                ->where('peralatan_id', $idPeralatan)
                ->select('id', 'pemesanan_id', 'jumlah')])
            ->get(['id', 'tanggal_mulai', 'tanggal_selesai']);
        $perubahanPerHari = [];

        foreach ($pemesanan as $booking) {
            $jumlah = (int) $booking->items->sum('jumlah');
            $mulai = Carbon::parse($booking->tanggal_mulai)->toDateString();
            $selesai = Carbon::parse($booking->tanggal_selesai)->addDay()->toDateString();
            $perubahanPerHari[$mulai] = ($perubahanPerHari[$mulai] ?? 0) + $jumlah;
            $perubahanPerHari[$selesai] = ($perubahanPerHari[$selesai] ?? 0) - $jumlah;
        }

        ksort($perubahanPerHari);
        $sedangTerpakai = 0;
        $maksimumTerpakai = 0;

        foreach ($perubahanPerHari as $perubahan) {
            $sedangTerpakai += $perubahan;
            $maksimumTerpakai = max($maksimumTerpakai, $sedangTerpakai);
        }

        return $maksimumTerpakai;
    }

    /**
     * Sisa stok untuk banyak alat sekaligus (hindari query per kartu).
     *
     * @param  array<int, int>  $idPeralatan
     * @return array<int, int>
     */
    public function petaSisaStok(array $idPeralatan, CarbonInterface|string $mulai, CarbonInterface|string $selesai): array
    {
        $id = array_values(array_unique(array_map('intval', $idPeralatan)));

        if ($id === []) {
            return [];
        }

        $stok = Peralatan::query()->whereIn('id', $id)->pluck('jumlah_stok', 'id');

        $terpakai = ItemPemesanan::query()
            ->selectRaw('peralatan_id, SUM(jumlah) as total')
            ->whereIn('peralatan_id', $id)
            ->whereHas('pemesanan', fn (Builder $query) => $this->pesananAktif($query, $mulai, $selesai))
            ->groupBy('peralatan_id')
            ->pluck('total', 'peralatan_id');

        $hasil = [];

        foreach ($id as $kunci) {
            $hasil[$kunci] = max(0, (int) $stok->get($kunci, 0) - (int) $terpakai->get($kunci, 0));
        }

        return $hasil;
    }

    /**
     * Lock stock rows in a stable order and reject reservations that exceed availability.
     *
     * @param  array<int, int>  $jumlahDiminta
     * @return Collection<int, Peralatan>
     */
    public function kunciDanPeriksaStok(array $jumlahDiminta, CarbonInterface|string $mulai, CarbonInterface|string $selesai): Collection
    {
        $idPeralatan = array_map('intval', array_keys($jumlahDiminta));
        $jumlahDiminta = array_map('intval', $jumlahDiminta);
        sort($idPeralatan, SORT_NUMERIC);

        if ($idPeralatan === []) {
            return collect();
        }

        $peralatan = Peralatan::query()
            ->whereIn('id', $idPeralatan)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $sisaStok = $this->petaSisaStok($idPeralatan, $mulai, $selesai);
        $kekurangan = [];

        foreach ($jumlahDiminta as $id => $diminta) {
            $tersedia = $sisaStok[(int) $id] ?? 0;

            if ($tersedia < $diminta) {
                $kekurangan[(int) $id] = [
                    'diminta' => $diminta,
                    'tersedia' => $tersedia,
                ];
            }
        }

        if ($kekurangan !== []) {
            throw new StockConflictException($kekurangan);
        }

        return $peralatan;
    }

    private function pesananAktif(Builder $query, CarbonInterface|string $mulai, CarbonInterface|string $selesai): Builder
    {
        $awal = Carbon::parse($mulai)->startOfDay();
        $akhir = Carbon::parse($selesai)->startOfDay();

        return $this->pesananBerstatusAktif($query)
            ->whereDate('tanggal_mulai', '<=', $akhir)
            ->whereDate('tanggal_selesai', '>=', $awal);
    }

    private function pesananBerstatusAktif(Builder $query): Builder
    {
        return $query
            ->whereIn('status', ['paid', 'pending'])
            ->where(function (Builder $builder): void {
                $builder->where('status', 'paid')
                    ->orWhere(function (Builder $pending): void {
                        $pending->where('status', 'pending')
                            ->whereDoesntHave('pembayaran', fn (Builder $bayar) => $bayar
                                ->whereNotNull('kedaluwarsa_pada')
                                ->where('kedaluwarsa_pada', '<=', now()));
                    });
            });
    }
}
