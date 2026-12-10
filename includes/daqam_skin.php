<?php
/** Helper tampilan Daqam Caffe — dipakai semua halaman modules/daqam/*.php */

function daqam_photo(string $file): string
{
    return base_url('/gambar/daqam/' . rawurlencode($file));
}

/** Foto minuman/menu berdasarkan id menu daqam_menu. */
function daqam_menu_photo(int $id): string
{
    static $map = [
        1  => 'latte.jpg',      // Kopi Susu
        2  => 'espresso.jpg',   // Kopi Hitam
        3  => 'hero.jpg',       // Americano
        4  => 'tea.jpg',        // Teh Tawar
        5  => 'tea.jpg',        // Teh Manis
        6  => 'friedrice.jpg',  // Nasi Goreng
        7  => 'friedrice.jpg',  // Ayam Geprek
        8  => 'bread.jpg',      // Roti Bakar
        9  => 'banana.jpg',     // Pisang raja
        10 => 'signature.jpg',  // Goroho
        11 => 'fries.jpg',      // French fries
        12 => 'noodles.jpg',    // Mie goreng
        13 => 'noodles.jpg',    // Mie kuah
        14 => 'bread.jpg',      // Omlet
    ];
    return daqam_photo($map[$id] ?? 'signature.jpg');
}

function daqam_kind_label(string $kind): string
{
    return ['bahan' => 'Bahan baku', 'jadi' => 'Barang jadi', 'kemasan' => 'Kemasan'][$kind] ?? $kind;
}
