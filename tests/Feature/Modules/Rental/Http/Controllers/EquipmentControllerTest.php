<?php

namespace Tests\Feature\Modules\Rental\Http\Controllers;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Modules\Booking\Models\Pemesanan;
use Modules\Identity\Models\User;
use Modules\Rental\Models\Peralatan;
use Modules\Rental\Models\TokoRental;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EquipmentControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_equipment_using_database_field_names(): void
    {
        $toko = $this->createTokoRental();
        $peralatan = Peralatan::query()->create([
            'toko_rental_id' => $toko->id,
            'nama' => 'Tenda Uji',
            'kategori' => 'Tenda',
            'tarif_harian' => 75000,
            'jumlah_stok' => 6,
        ]);

        Sanctum::actingAs($this->createUser('customer'));

        $response = $this->getJson('/api/equipments');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.id', $peralatan->id)
            ->assertJsonPath('data.0.nama', 'Tenda Uji')
            ->assertJsonPath('data.0.tarif_harian', 75000)
            ->assertJsonPath('data.0.jumlah_stok', 6)
            ->assertJsonPath('data.0.sisa_stok', 6)
            ->assertJsonMissingPath('data.0.name');
    }

    public function test_catalog_filters_search_category_paginates_and_reports_date_range_stock(): void
    {
        $this->freezeTime();
        $toko = $this->createTokoRental();
        $equipment = $this->createEquipment($toko, 'Tenda Stok', 'Tenda', 5);
        $this->createEquipment($toko, 'Sleeping Bag', 'Tidur', 3);
        $tanggalMulai = today()->addDays(3);
        $tanggalSelesai = today()->addDays(4);
        $this->createReservation($equipment, $tanggalMulai->toDateString(), $tanggalSelesai->toDateString(), 2);
        Sanctum::actingAs($this->createUser('customer'));

        $response = $this->getJson('/api/equipments?search=Tenda&kategori=Tenda&per_page=1&tanggal_mulai='.$tanggalMulai->toDateString().'&tanggal_selesai='.$tanggalSelesai->toDateString());

        $response->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('data.0.id', $equipment->id)
            ->assertJsonPath('data.0.sisa_stok', 3);
    }

    public function test_customer_can_get_equipment_detail_and_missing_equipment_returns_404(): void
    {
        $equipment = $this->createEquipment($this->createTokoRental(), 'Tenda Detail', 'Tenda', 4);
        Sanctum::actingAs($this->createUser('customer'));

        $this->getJson('/api/equipments/'.$equipment->id)
            ->assertOk()
            ->assertJsonPath('data.nama', 'Tenda Detail')
            ->assertJsonPath('data.sisa_stok', 4);

        $this->getJson('/api/equipments/999999')
            ->assertNotFound()
            ->assertJsonPath('success', false);
    }

    public function test_valid_payload_creates_equipment_and_returns_201(): void
    {
        $toko = $this->createTokoRental();
        Sanctum::actingAs($this->createUser('admin'));

        $response = $this->postJson('/api/equipments', [
            'toko_rental_id' => $toko->id,
            'nama' => 'Kompor Portable',
            'kategori' => 'Alat Masak',
            'tarif_harian' => 20000,
            'jumlah_stok' => 4,
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.nama', 'Kompor Portable')
            ->assertJsonPath('data.toko_rental_id', $toko->id);

        $this->assertDatabaseHas('peralatan', [
            'toko_rental_id' => $toko->id,
            'nama' => 'Kompor Portable',
            'kategori' => 'Alat Masak',
            'tarif_harian' => 20000,
            'jumlah_stok' => 4,
        ]);
    }

    public function test_admin_can_update_equipment(): void
    {
        $equipment = $this->createEquipment($this->createTokoRental(), 'Tenda Lama', 'Tenda', 3);
        Sanctum::actingAs($this->createUser('admin'));

        $this->putJson('/api/equipments/'.$equipment->id, [
            'toko_rental_id' => $equipment->toko_rental_id,
            'nama' => 'Tenda Baru',
            'kategori' => 'Tenda',
            'tarif_harian' => 85000,
            'jumlah_stok' => 5,
        ])
            ->assertOk()
            ->assertJsonPath('data.nama', 'Tenda Baru')
            ->assertJsonPath('data.jumlah_stok', 5);

        $this->assertDatabaseHas('peralatan', [
            'id' => $equipment->id,
            'nama' => 'Tenda Baru',
            'tarif_harian' => 85000,
            'jumlah_stok' => 5,
        ]);
    }

    public function test_returns_409_when_stock_is_reduced_below_peak_overlapping_bookings(): void
    {
        $this->freezeTime();
        $equipment = $this->createEquipment($this->createTokoRental(), 'Tenda Terjadwal', 'Tenda', 5);
        $this->createReservation($equipment, today()->addDays(3)->toDateString(), today()->addDays(4)->toDateString(), 2);
        $this->createReservation($equipment, today()->addDays(5)->toDateString(), today()->addDays(6)->toDateString(), 2);
        Sanctum::actingAs($this->createUser('admin'));

        $this->putJson('/api/equipments/'.$equipment->id, [
            'toko_rental_id' => $equipment->toko_rental_id,
            'nama' => 'Tenda Terjadwal',
            'kategori' => 'Tenda',
            'tarif_harian' => 75000,
            'jumlah_stok' => 1,
        ])
            ->assertConflict()
            ->assertJsonPath('errors.jumlah_stok.0', 'Jumlah stok minimum saat ini adalah 2 unit.');

        $this->assertDatabaseHas('peralatan', [
            'id' => $equipment->id,
            'jumlah_stok' => 5,
        ]);
    }

    public function test_admin_can_delete_equipment_without_booking_history(): void
    {
        $equipment = $this->createEquipment($this->createTokoRental(), 'Tenda Hapus', 'Tenda', 2);
        Sanctum::actingAs($this->createUser('admin'));

        $this->deleteJson('/api/equipments/'.$equipment->id)
            ->assertOk()
            ->assertJsonPath('data', null);

        $this->assertDatabaseMissing('peralatan', ['id' => $equipment->id]);
    }

    public function test_returns_409_when_equipment_has_booking_history(): void
    {
        $this->freezeTime();
        $equipment = $this->createEquipment($this->createTokoRental(), 'Tenda Terpakai', 'Tenda', 2);
        $this->createReservation($equipment, today()->toDateString(), today()->addDay()->toDateString(), 1);
        Sanctum::actingAs($this->createUser('admin'));

        $this->deleteJson('/api/equipments/'.$equipment->id)
            ->assertConflict()
            ->assertJsonPath('success', false);

        $this->assertDatabaseHas('peralatan', ['id' => $equipment->id]);
    }

    public function test_customer_cannot_view_equipment_from_an_inactive_rental_store(): void
    {
        $equipment = $this->createEquipment($this->createTokoRental(), 'Tenda Nonaktif', 'Tenda', 2);
        $equipment->toko()->update(['status' => 'pending']);
        Sanctum::actingAs($this->createUser('customer'));

        $this->getJson('/api/equipments')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->getJson('/api/equipments/'.$equipment->id)
            ->assertNotFound();
    }

    public function test_missing_rental_store_returns_422_without_creating_equipment(): void
    {
        Sanctum::actingAs($this->createUser('admin'));

        $response = $this->postJson('/api/equipments', [
            'nama' => 'Kompor Portable',
            'kategori' => 'Alat Masak',
            'tarif_harian' => 20000,
            'jumlah_stok' => 4,
        ]);

        $response->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['errors' => ['toko_rental_id']]);

        $this->assertDatabaseMissing('peralatan', [
            'nama' => 'Kompor Portable',
        ]);
    }

    public function test_unknown_rental_store_returns_422_without_creating_equipment(): void
    {
        Sanctum::actingAs($this->createUser('admin'));

        $response = $this->postJson('/api/equipments', [
            'toko_rental_id' => 999999,
            'nama' => 'Kompor Portable',
            'kategori' => 'Alat Masak',
            'tarif_harian' => 20000,
            'jumlah_stok' => 4,
        ]);

        $response->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['errors' => ['toko_rental_id']]);

        $this->assertDatabaseMissing('peralatan', [
            'nama' => 'Kompor Portable',
        ]);
    }

    #[DataProvider('nonAdminRoles')]
    public function test_returns_403_when_a_non_admin_creates_equipment(string $role): void
    {
        Sanctum::actingAs($this->createUser($role));

        $response = $this->postJson('/api/equipments', [
            'toko_rental_id' => 1,
            'nama' => 'Kompor Portable',
            'kategori' => 'Alat Masak',
            'tarif_harian' => 20000,
            'jumlah_stok' => 4,
        ]);

        $response->assertForbidden()
            ->assertJsonPath('success', false);

        $this->assertDatabaseMissing('peralatan', [
            'nama' => 'Kompor Portable',
        ]);
    }

    public static function nonAdminRoles(): array
    {
        return [
            'customer' => ['customer'],
            'guide' => ['guide'],
            'rental' => ['rental'],
        ];
    }

    public function test_api_rejects_requests_without_valid_tokens(): void
    {
        $this->getJson('/api/equipments')
            ->assertUnauthorized()
            ->assertJsonPath('success', false);

        $this->withHeader('Authorization', 'Bearer invalid-token')
            ->getJson('/api/equipments')
            ->assertUnauthorized()
            ->assertJsonPath('success', false);
    }

    private function createTokoRental(): TokoRental
    {
        return TokoRental::query()->create([
            'user_id' => $this->createUser('rental')->id,
            'nama_toko' => 'Rinjani Gear',
            'status' => 'active',
            'aktif' => true,
        ]);
    }

    private function createEquipment(TokoRental $toko, string $name, string $category, int $stock): Peralatan
    {
        return Peralatan::query()->create([
            'toko_rental_id' => $toko->id,
            'nama' => $name,
            'kategori' => $category,
            'tarif_harian' => 75000,
            'jumlah_stok' => $stock,
        ]);
    }

    private function createReservation(Peralatan $equipment, string $start, string $end, int $quantity): Pemesanan
    {
        $booking = Pemesanan::query()->create([
            'kode_pemesanan' => 'RJN-'.fake()->unique()->numerify('2026-####'),
            'nama_ketua' => 'Pelanggan Uji',
            'email_ketua' => fake()->unique()->safeEmail(),
            'telepon_ketua' => '081234567890',
            'nik_ketua' => '5201021908950001',
            'tanggal_mulai' => $start,
            'tanggal_selesai' => $end,
            'total_hari' => 2,
            'total_tagihan' => 150000,
            'status' => 'paid',
        ]);

        $booking->items()->create([
            'peralatan_id' => $equipment->id,
            'jumlah' => $quantity,
            'tarif_per_hari_snapshot' => $equipment->tarif_harian,
            'subtotal' => 150000,
        ]);

        return $booking;
    }

    private function createUser(string $role): User
    {
        return User::query()->create([
            'nama' => 'Test User',
            'email' => fake()->unique()->safeEmail(),
            'password' => Hash::make('password'),
            'peran' => $role,
        ]);
    }
}
