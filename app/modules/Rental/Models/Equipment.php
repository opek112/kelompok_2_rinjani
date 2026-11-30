<?php

namespace Modules\Rental\Models;

class Equipment extends Peralatan
{
    protected $fillable = [
        'toko_rental_id',
        'nama',
        'kategori',
        'deskripsi',
        'path_gambar',
        'tarif_harian',
        'jumlah_stok',
        'pos',
        'kapasitas',
        'berat',
        'material',
        'dimensi',
        'rating',
        'jumlah_ulasan',
        'galeri',
        'sorotan',
    ];
}
