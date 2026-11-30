<?php

namespace Tests\Feature\Modules\Booking\Http\Controllers;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Modules\Booking\Models\Pemesanan;
use Modules\Identity\Models\User;
use Modules\Payment\Models\Pembayaran;
use Modules\Rental\Models\Peralatan;
use Modules\Rental\Models\TokoRental;
use Tests\TestCase;

class ApiBookingControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_booking_is_visible_to_admin_and_status_updates_flow_to_customer(): void
    {
        $this->freezeTime();
        $customer = $this->createUser('customer', '081234567890');
        $admin = $this->createUser('admin');
        $equipment = $this->createEquipment($this->createTokoRental(), 5);
        $start = today()->addDays(3);
        $end = today()->addDays(4);
        $token = $customer->createToken('flutter')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/bookings', [
                'tanggal_mulai' => $start->toDateString(),
                'tanggal_selesai' => $end->toDateString(),
                'nik_ketua' => '5201021908950001',
                'items' => [
                    ['equipment_id' => $equipment->id, 'jumlah' => 2],
                ],
                'total_harga' => 1,
            ]);

        $bookingId = $response->json('data.id');
        $itemPemesananId = Pemesanan::query()->findOrFail($bookingId)->items()->value('id');
        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'menunggu_pembayaran')
            ->assertJsonPath('data.total_harga', 305000)
            ->assertJsonPath('data.denda_total', 0)
            ->assertJsonPath('data.items.0.item_pemesanan_id', $itemPemesananId)
            ->assertJsonPath('data.items.0.harga_satuan', 75000)
            ->assertJsonPath('data.items.0.subtotal', 300000);

        $this->assertDatabaseHas('pemesanan', [
            'id' => $bookingId,
            'pelanggan_id' => $customer->id,
            'status' => 'pending',
            'total_tagihan' => 305000,
        ]);
        $this->assertDatabaseHas('pembayaran', [
            'pemesanan_id' => $bookingId,
            'nominal' => 305000,
            'status_pembayaran' => 'pending',
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/bookings')
            ->assertOk()
            ->assertJsonPath('data.0.id', $bookingId)
            ->assertJsonPath('data.0.status', 'menunggu_pembayaran');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/equipments?'.http_build_query([
                'tanggal_mulai' => $start->toDateString(),
                'tanggal_selesai' => $end->toDateString(),
            ]))
            ->assertOk()
            ->assertJsonPath('data.0.sisa_stok', 3);

        Sanctum::actingAs($admin);

        $this->getJson('/api/bookings')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $bookingId);

        $this->patchJson('/api/bookings/'.$bookingId.'/status', ['status' => 'dibayar'])
            ->assertOk()
            ->assertJsonPath('data.status', 'dibayar');

        $this->assertDatabaseHas('pembayaran', [
            'pemesanan_id' => $bookingId,
            'status_pembayaran' => 'settlement',
        ]);

        $this->patchJson('/api/bookings/'.$bookingId.'/status', ['status' => 'diambil'])
            ->assertOk()
            ->assertJsonPath('data.status', 'diambil');

        $this->patchJson('/api/bookings/'.$bookingId.'/status', ['status' => 'dikembalikan'])
            ->assertOk()
            ->assertJsonPath('data.status', 'dikembalikan');

        $booking = Pemesanan::query()->findOrFail($bookingId);
        $this->assertSame('completed', $booking->status);
        $this->assertNotNull($booking->waktu_serah_terima);
        $this->assertNotNull($booking->waktu_pengembalian);
        $this->assertDatabaseHas('pengembalian_peralatan', [
            'item_pemesanan_id' => $booking->items()->value('id'),
            'jumlah_baik' => 2,
            'jumlah_rusak' => 0,
            'jumlah_hilang' => 0,
            'denda' => 0,
        ]);
        $this->assertSame(0.0, $booking->denda_total);
    }

    public function test_returns_409_when_booking_requests_unavailable_stock(): void
    {
        $this->freezeTime();
        $customer = $this->createUser('customer', '081234567890');
        $equipment = $this->createEquipment($this->createTokoRental(), 2);
        $this->createExistingBooking($customer, $equipment, 2, 'paid');
        Sanctum::actingAs($customer);

        $this->postJson('/api/bookings', [
            'tanggal_mulai' => today()->addDay()->toDateString(),
            'tanggal_selesai' => today()->addDays(2)->toDateString(),
            'nik_ketua' => '5201021908950001',
            'items' => [
                ['equipment_id' => $equipment->id, 'jumlah' => 1],
            ],
        ])
            ->assertConflict()
            ->assertJsonPath('success', false)
            ->assertJsonFragment([
                'items.0.jumlah' => ['Stok tersedia 0 unit, diminta 1 unit.'],
            ]);

        $this->assertDatabaseCount('pemesanan', 1);
    }

    public function test_returns_422_when_booking_has_invalid_dates_and_item_quantities(): void
    {
        $this->freezeTime();
        $customer = $this->createUser('customer', '081234567890');
        $equipment = $this->createEquipment($this->createTokoRental(), 2);
        Sanctum::actingAs($customer);

        $this->postJson('/api/bookings', [
            'tanggal_mulai' => today()->addDays(2)->toDateString(),
            'tanggal_selesai' => today()->addDay()->toDateString(),
            'nik_ketua' => '5201021908950001',
            'items' => [
                ['equipment_id' => $equipment->id, 'jumlah' => 0],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonStructure(['errors' => ['tanggal_selesai', 'items.0.jumlah']]);

        $this->assertDatabaseCount('pemesanan', 0);
    }

    public function test_customer_history_and_detail_do_not_expose_another_customers_booking(): void
    {
        $this->freezeTime();
        $customer = $this->createUser('customer', '081234567890');
        $otherCustomer = $this->createUser('customer', '081234567891');
        $equipment = $this->createEquipment($this->createTokoRental(), 4);
        $ownBooking = $this->createExistingBooking($customer, $equipment, 1, 'pending');
        $otherBooking = $this->createExistingBooking($otherCustomer, $equipment, 1, 'pending');
        Sanctum::actingAs($customer);

        $this->getJson('/api/bookings')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $ownBooking->id);

        $this->getJson('/api/bookings/'.$ownBooking->id)
            ->assertOk()
            ->assertJsonPath('data.id', $ownBooking->id);

        $this->getJson('/api/bookings/'.$otherBooking->id)
            ->assertNotFound()
            ->assertJsonPath('success', false);
    }

    public function test_returns_403_when_non_customer_creates_booking(): void
    {
        $this->freezeTime();
        $rental = $this->createUser('rental');
        Sanctum::actingAs($rental);

        $this->postJson('/api/bookings', [])
            ->assertForbidden()
            ->assertJsonPath('success', false);
    }

    public function test_returns_403_when_customer_changes_booking_status(): void
    {
        $this->freezeTime();
        $booking = $this->createExistingBooking(
            $this->createUser('customer', '081234567890'),
            $this->createEquipment($this->createTokoRental(), 2),
            1,
            'pending',
        );
        Sanctum::actingAs($this->createUser('customer', '081234567892'));

        $this->patchJson('/api/bookings/'.$booking->id.'/status', ['status' => 'dibatalkan'])
            ->assertForbidden()
            ->assertJsonPath('success', false);
    }

    public function test_returns_409_when_admin_returns_booking_before_handover(): void
    {
        $this->freezeTime();
        $booking = $this->createExistingBooking(
            $this->createUser('customer', '081234567890'),
            $this->createEquipment($this->createTokoRental(), 2),
            1,
            'pending',
        );
        Sanctum::actingAs($this->createUser('admin'));

        $this->patchJson('/api/bookings/'.$booking->id.'/status', ['status' => 'dikembalikan'])
            ->assertStatus(409)
            ->assertJsonPath('success', false);

        $this->assertDatabaseHas('pemesanan', [
            'id' => $booking->id,
            'status' => 'pending',
        ]);
    }

    public function test_admin_can_cancel_a_pending_booking_and_release_its_stock(): void
    {
        $this->freezeTime();
        $customer = $this->createUser('customer', '081234567890');
        $equipment = $this->createEquipment($this->createTokoRental(), 2);
        $booking = $this->createExistingBooking($customer, $equipment, 1, 'pending');
        Sanctum::actingAs($this->createUser('admin'));

        $this->patchJson('/api/bookings/'.$booking->id.'/status', ['status' => 'dibatalkan'])
            ->assertOk()
            ->assertJsonPath('data.status', 'dibatalkan');

        $this->assertDatabaseHas('pemesanan', [
            'id' => $booking->id,
            'status' => 'cancelled',
        ]);
        $this->assertDatabaseHas('pembayaran', [
            'pemesanan_id' => $booking->id,
            'status_pembayaran' => 'expire',
        ]);

        $this->getJson('/api/equipments?'.http_build_query([
            'tanggal_mulai' => today()->addDay()->toDateString(),
            'tanggal_selesai' => today()->addDays(2)->toDateString(),
        ]))
            ->assertOk()
            ->assertJsonPath('data.0.sisa_stok', 2);
    }

    public function test_admin_can_record_return_condition_details(): void
    {
        $this->freezeTime();
        $customer = $this->createUser('customer', '081234567890');
        $booking = $this->createExistingBooking(
            $customer,
            $this->createEquipment($this->createTokoRental(), 2),
            2,
            'paid',
        );
        $booking->update(['waktu_serah_terima' => now()->subDay()]);
        $item = $booking->items()->firstOrFail();
        Sanctum::actingAs($this->createUser('admin'));

        $this->patchJson('/api/bookings/'.$booking->id.'/status', [
            'status' => 'dikembalikan',
            'catatan_pengembalian' => 'Pemeriksaan selesai.',
            'items' => [
                [
                    'item_pemesanan_id' => $item->id,
                    'baik' => 1,
                    'rusak' => 1,
                    'hilang' => 0,
                    'catatan' => 'Satu tiang retak.',
                    'denda' => 25000,
                ],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'dikembalikan')
            ->assertJsonPath('data.items.0.pengembalian.jumlah_rusak', 1)
            ->assertJsonPath('data.denda_total', 25000);

        $this->assertDatabaseHas('pengembalian_peralatan', [
            'item_pemesanan_id' => $item->id,
            'jumlah_baik' => 1,
            'jumlah_rusak' => 1,
            'jumlah_hilang' => 0,
            'catatan' => 'Satu tiang retak.',
            'denda' => 25000,
        ]);
        $this->assertDatabaseHas('pemesanan', [
            'id' => $booking->id,
            'catatan_pengembalian' => 'Pemeriksaan selesai.',
            'denda_total' => 25000,
        ]);
    }

    public function test_returns_422_when_return_details_do_not_account_for_every_item(): void
    {
        $this->freezeTime();
        $customer = $this->createUser('customer', '081234567890');
        $booking = $this->createExistingBooking(
            $customer,
            $this->createEquipment($this->createTokoRental(), 2),
            2,
            'paid',
        );
        $booking->update(['waktu_serah_terima' => now()->subDay()]);
        $item = $booking->items()->firstOrFail();
        Sanctum::actingAs($this->createUser('admin'));

        $this->patchJson('/api/bookings/'.$booking->id.'/status', [
            'status' => 'dikembalikan',
            'items' => [
                [
                    'item_pemesanan_id' => $item->id,
                    'baik' => 1,
                    'rusak' => 0,
                    'hilang' => 0,
                ],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonPath('success', false);

        $this->assertDatabaseHas('pemesanan', [
            'id' => $booking->id,
            'status' => 'paid',
        ]);
        $this->assertDatabaseMissing('pengembalian_peralatan', [
            'item_pemesanan_id' => $item->id,
        ]);
    }

    private function createUser(string $role, ?string $phone = null): User
    {
        return User::query()->create([
            'nama' => 'Test Customer',
            'email' => fake()->unique()->safeEmail(),
            'no_telepon' => $phone,
            'password' => Hash::make('password'),
            'peran' => $role,
        ]);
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

    private function createEquipment(TokoRental $toko, int $stock): Peralatan
    {
        return Peralatan::query()->create([
            'toko_rental_id' => $toko->id,
            'nama' => 'Tenda Test',
            'kategori' => 'Tenda',
            'tarif_harian' => 75000,
            'jumlah_stok' => $stock,
        ]);
    }

    private function createExistingBooking(User $customer, Peralatan $equipment, int $quantity, string $status): Pemesanan
    {
        $booking = Pemesanan::query()->create([
            'kode_pemesanan' => 'RJN-'.fake()->unique()->numerify('2026-####'),
            'pelanggan_id' => $customer->id,
            'nama_ketua' => $customer->nama,
            'email_ketua' => $customer->email,
            'telepon_ketua' => $customer->no_telepon ?? '081234567890',
            'nik_ketua' => '5201021908950001',
            'tanggal_mulai' => today()->addDay()->toDateString(),
            'tanggal_selesai' => today()->addDays(2)->toDateString(),
            'total_hari' => 2,
            'total_tagihan' => 155000,
            'status' => $status,
        ]);

        $booking->items()->create([
            'peralatan_id' => $equipment->id,
            'jumlah' => $quantity,
            'tarif_per_hari_snapshot' => $equipment->tarif_harian,
            'subtotal' => 150000,
        ]);

        if ($status === 'pending') {
            Pembayaran::query()->create([
                'pemesanan_id' => $booking->id,
                'referensi_pembayaran' => 'QRIS-'.$booking->kode_pemesanan,
                'nominal' => 155000,
                'status_pembayaran' => 'pending',
                'kedaluwarsa_pada' => now()->addMinutes(15),
            ]);
        }

        return $booking;
    }
}
