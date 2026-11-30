<?php

namespace Modules\Rental\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Modules\Booking\Models\ItemPemesanan;
use Modules\Rental\Exceptions\StockConflictException;
use Modules\Rental\Models\Equipment;
use Modules\Rental\Support\StokService;

class EquipmentController extends Controller
{
    public function index(Request $request, StokService $stok): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'search' => ['sometimes', 'string', 'max:100'],
            'kategori' => ['sometimes', 'string', 'max:100'],
            'tanggal_mulai' => ['sometimes', 'required_with:tanggal_selesai', 'date', 'after_or_equal:today'],
            'tanggal_selesai' => ['sometimes', 'required_with:tanggal_mulai', 'date', 'after_or_equal:tanggal_mulai'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator);
        }

        $filters = $validator->validated();
        $mulai = $filters['tanggal_mulai'] ?? today()->toDateString();
        $selesai = $filters['tanggal_selesai'] ?? $mulai;
        $query = Equipment::query();

        if ($request->user()->peran !== 'admin') {
            $query->whereHas('toko', fn ($builder) => $builder
                ->where('status', 'active')
                ->where('aktif', true));
        }

        if (filled($filters['search'] ?? null)) {
            $search = $filters['search'];

            $query->where(fn ($builder) => $builder
                ->where('nama', 'like', '%'.$search.'%')
                ->orWhere('deskripsi', 'like', '%'.$search.'%'));
        }

        if (filled($filters['kategori'] ?? null)) {
            $query->where('kategori', $filters['kategori']);
        }

        $paginator = $query
            ->orderBy('id')
            ->paginate($filters['per_page'] ?? 15)
            ->appends($request->query());
        $sisaStok = $stok->petaSisaStok(
            $paginator->getCollection()->modelKeys(),
            $mulai,
            $selesai,
        );

        return response()->json([
            'success' => true,
            'message' => 'Daftar peralatan sewa berhasil diambil.',
            'data' => $paginator->getCollection()
                ->map(fn (Equipment $equipment): array => $this->equipmentData(
                    $equipment,
                    $sisaStok[$equipment->id] ?? 0,
                ))
                ->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, int $id, StokService $stok): JsonResponse
    {
        $tanggal = $this->availabilityDates($request);

        if ($tanggal instanceof JsonResponse) {
            return $tanggal;
        }

        $query = Equipment::query()->whereKey($id);

        if ($request->user()->peran !== 'admin') {
            $query->whereHas('toko', fn ($builder) => $builder
                ->where('status', 'active')
                ->where('aktif', true));
        }

        $equipment = $query->first();

        if ($equipment === null) {
            return $this->error('Peralatan tidak ditemukan.', 404);
        }

        $sisaStok = $stok->sisaStok($equipment->id, $tanggal['mulai'], $tanggal['selesai']);

        return response()->json([
            'success' => true,
            'message' => 'Detail peralatan berhasil diambil.',
            'data' => $this->equipmentData($equipment, $sisaStok),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validatedEquipment($request);

        if ($data instanceof JsonResponse) {
            return $data;
        }

        $equipment = Equipment::query()->create($data);

        return response()->json([
            'success' => true,
            'message' => 'Peralatan berhasil ditambahkan.',
            'data' => $this->equipmentData($equipment, (int) $equipment->jumlah_stok),
        ], 201);
    }

    public function update(Request $request, int $id, StokService $stok): JsonResponse
    {
        $data = $this->validatedEquipment($request);

        if ($data instanceof JsonResponse) {
            return $data;
        }

        try {
            $equipment = DB::transaction(function () use ($data, $id, $stok): ?Equipment {
                $equipment = Equipment::query()->whereKey($id)->lockForUpdate()->first();

                if ($equipment === null) {
                    return null;
                }

                $minimumStock = $stok->maksimumTerpakai($equipment->id);

                if ((int) $data['jumlah_stok'] < $minimumStock) {
                    throw new StockConflictException(
                        [$equipment->id => [
                            'diminta' => (int) $data['jumlah_stok'],
                            'tersedia' => $minimumStock,
                        ]],
                        'Jumlah stok tidak dapat dikurangi di bawah jumlah yang sudah dipesan.',
                    );
                }

                $equipment->update($data);

                return $equipment;
            });
        } catch (StockConflictException $exception) {
            $minimumStock = max(array_column($exception->kekurangan, 'tersedia'));

            return $this->error($exception->getMessage(), 409, [
                'jumlah_stok' => ['Jumlah stok minimum saat ini adalah '.$minimumStock.' unit.'],
            ]);
        }

        if ($equipment === null) {
            return $this->error('Peralatan tidak ditemukan.', 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Peralatan berhasil diperbarui.',
            'data' => $this->equipmentData(
                $equipment,
                $stok->sisaStok($equipment->id, today(), today()),
            ),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $result = DB::transaction(function () use ($id): ?bool {
            $equipment = Equipment::query()->whereKey($id)->lockForUpdate()->first();

            if ($equipment === null) {
                return null;
            }

            if (ItemPemesanan::query()->where('peralatan_id', $equipment->id)->exists()) {
                return false;
            }

            $equipment->delete();

            return true;
        });

        if ($result === null) {
            return $this->error('Peralatan tidak ditemukan.', 404);
        }

        if (! $result) {
            return $this->error('Peralatan yang sudah pernah dipesan tidak dapat dihapus.', 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Peralatan berhasil dihapus.',
            'data' => null,
        ]);
    }

    /**
     * @return array<string, mixed>|JsonResponse
     */
    private function validatedEquipment(Request $request): array|JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'toko_rental_id' => ['required', 'integer', 'exists:toko_rental,id'],
            'nama' => ['required', 'string', 'max:255'],
            'kategori' => ['required', 'string', 'max:255'],
            'deskripsi' => ['nullable', 'string'],
            'path_gambar' => ['nullable', 'string', 'max:255'],
            'tarif_harian' => ['required', 'numeric', 'min:0'],
            'jumlah_stok' => ['required', 'integer', 'min:0'],
            'pos' => ['nullable', 'string', 'max:255'],
            'kapasitas' => ['nullable', 'string', 'max:255'],
            'berat' => ['nullable', 'string', 'max:255'],
            'material' => ['nullable', 'string', 'max:255'],
            'dimensi' => ['nullable', 'string', 'max:255'],
            'rating' => ['nullable', 'numeric', 'between:0,9.9'],
            'jumlah_ulasan' => ['nullable', 'integer', 'min:0'],
            'galeri' => ['nullable', 'array'],
            'galeri.*' => ['string'],
            'sorotan' => ['nullable', 'boolean'],
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator);
        }

        return $validator->validated();
    }

    /**
     * @return array{mulai: string, selesai: string}|JsonResponse
     */
    private function availabilityDates(Request $request): array|JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'tanggal_mulai' => ['sometimes', 'required_with:tanggal_selesai', 'date', 'after_or_equal:today'],
            'tanggal_selesai' => ['sometimes', 'required_with:tanggal_mulai', 'date', 'after_or_equal:tanggal_mulai'],
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator);
        }

        $tanggal = $validator->validated();
        $mulai = $tanggal['tanggal_mulai'] ?? today()->toDateString();

        return [
            'mulai' => $mulai,
            'selesai' => $tanggal['tanggal_selesai'] ?? $mulai,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function equipmentData(Equipment $equipment, int $sisaStok): array
    {
        return [
            'id' => $equipment->id,
            'toko_rental_id' => $equipment->toko_rental_id,
            'nama' => $equipment->nama,
            'kategori' => $equipment->kategori,
            'deskripsi' => $equipment->deskripsi,
            'path_gambar' => $equipment->path_gambar,
            'tarif_harian' => $equipment->tarif_harian,
            'jumlah_stok' => $equipment->jumlah_stok,
            'sisa_stok' => $sisaStok,
            'pos' => $equipment->pos,
            'kapasitas' => $equipment->kapasitas,
            'berat' => $equipment->berat,
            'material' => $equipment->material,
            'dimensi' => $equipment->dimensi,
            'rating' => $equipment->rating,
            'jumlah_ulasan' => $equipment->jumlah_ulasan,
            'galeri' => $equipment->galeri,
            'sorotan' => $equipment->sorotan,
        ];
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
