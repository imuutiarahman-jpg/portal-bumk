<?php
require_once __DIR__ . '/../../config/app.php';

$title = 'Daqam Caffe — Kopi Spesialti UMGO';
$isPublic = true;
$activeUnit = 'daqam';
$bodyClass = 'daqam-site';
$pageCss = '/assets/css/daqam-cafe.css';
$pageJs = '/assets/js/daqam-cafe.js';

// Menu diambil langsung dari database agar harga mengikuti input manual di menu.php.
$menuRows = [];
try {
    $menuRows = all("SELECT m.id, m.name, m.icon, m.price, c.name category
                     FROM daqam_menu m JOIN daqam_categories c ON c.id=m.category_id
                     WHERE c.name IN ('Kopi','Non-Kopi') AND m.status='tersedia'
                     ORDER BY c.id, m.id");
} catch (Throwable $e) {
    $menuRows = [];
}

$beans = [
    ['name' => 'Gayo', 'origin' => 'Aceh, Sumatera', 'alt' => '1.200 – 1.600 mdpl',
     'variety' => 'Arabika', 'process' => 'Full Washed', 'notes' => 'Citrus, cokelat, floral',
     'img' => 'beans.jpg', 'desc' => 'Dikenal dengan keasaman cerah dan badan yang bersih. Pilihan untuk Anda yang menyukai kopi ringan namun berkarakter.'],
    ['name' => 'Toraja', 'origin' => 'Sulawesi Selatan', 'alt' => '1.000 – 1.500 mdpl',
     'variety' => 'Arabika', 'process' => 'Semi-washed', 'notes' => 'Rempah, karamel, cokelat',
     'img' => 'brewing.jpg', 'desc' => 'Manis alami dengan sentuhan rempah khas dataran tinggi Toraja. Cocok dinikmati hangat maupun dingin.'],
    ['name' => 'Java', 'origin' => 'Jawa Timur', 'alt' => '1.000 – 1.400 mdpl',
     'variety' => 'Arabika', 'process' => 'Wet-hulled', 'notes' => 'Tanah, cedar, cokelat hitam',
     'img' => 'signature.jpg', 'desc' => 'Badan tebal dan rasa bumi yang dalam, menghadirkan karakter kopi Nusantara yang berani.'],
    ['name' => 'Flores', 'origin' => 'Manggarai, NTT', 'alt' => '1.200 – 1.700 mdpl',
     'variety' => 'Arabika', 'process' => 'Natural', 'notes' => 'Buah merah, madu, cokelat',
     'img' => 'hero.jpg', 'desc' => 'Proses natural menghasilkan manis buah yang melimpah dengan aftertaste cokelat yang panjang.'],
];

$brews = [
    ['no' => '01', 'icon' => 'bi-droplet', 'name' => 'V60 Pour Over',
     'desc' => 'Ekstraksi tetes demi tetes dengan kontrol suhu dan timing. Menghasilkan cangkir bersih, transparan, dan kaya nuansa asal biji.'],
    ['no' => '02', 'icon' => 'bi-cup-hot', 'name' => 'Espresso',
     'desc' => 'Tekanan tinggi dalam 25–30 detik menghasilkan crema tebal dan rasa terkonsentrasi. Favorit untuk kopi susu kami.'],
    ['no' => '03', 'icon' => 'bi-cup', 'name' => 'French Press',
     'desc' => 'Perendaman penuh dengan plunger menghasilkan badan minuman yang padat dan minyak alami kopi tetap terjaga.'],
    ['no' => '04', 'icon' => 'bi-snow', 'name' => 'Cold Brew',
     'desc' => 'Diseduh dingin selama 12–18 jam. Rasa manis, rendah asam, dan sangat menyegarkan untuk hari-hari panas Gorontalo.'],
];

$reviews = [
    ['name' => 'Rani P.', 'role' => 'Mahasiswa UMGO', 'stars' => 5,
     'text' => 'Tempat favorit nugas sekaligus ngopi. Kopi susunya konsisten enak dan baristanya ramah banget nanya selera.'],
    ['name' => 'Pak Dedi', 'role' => 'Dosen Fakultas Agama Islam', 'stars' => 5,
     'text' => 'Aroma bijinya terasa dari luar. Saya suka V60 Gayo — bersih dan ada sentuhan citrus yang pas.'],
    ['name' => 'Nadia S.', 'role' => 'Alumni UMGO', 'stars' => 4,
     'text' => 'Cold brew-nya manis alami, cocok buat istirahat siang. Suasana kedai bikin betah lama-lama.'],
];

require_once __DIR__ . '/../../includes/header.php';
?>

<nav class="dq-subnav" aria-label="Navigasi Daqam Caffe">
    <div class="dq-subnav-inner">
        <a href="#beranda">Beranda</a>
        <a href="#biji">Biji Kopi</a>
        <a href="#menu">Menu</a>
        <a href="#seduh">Cara Seduh</a>
        <a href="#ulasan">Ulasan</a>
        <a href="#kontak">Kontak</a>
    </div>
</nav>

<section class="dq-hero" id="beranda" aria-labelledby="dqHeroTitle">
    <div class="dq-hero-media" aria-hidden="true">
        <img src="<?= base_url('/gambar/daqam/hero.jpg') ?>" alt="">
    </div>
    <div class="dq-hero-inner">
        <span class="dq-kicker"><i class="bi bi-cup-hot-fill"></i> Badan Usaha Milik Kampus · UMGO</span>
        <h1 id="dqHeroTitle">Kopi spesialti,<br>diracik dengan jiwa kampus.</h1>
        <p>Daqam Caffe menyajikan biji kopi Nusantara pilihan, diseduh oleh barista yang paham karakter setiap biji. Hangat, jujur, dan selalu dekat dengan keseharian Anda.</p>
        <div class="dq-hero-actions">
            <a class="dq-btn dq-btn-primary" href="#menu"><i class="bi bi-journal-bookmark"></i> Lihat Menu</a>
            <a class="dq-btn dq-btn-ghost" href="#kontak"><i class="bi bi-geo-alt"></i> Rencanakan Kunjungan</a>
        </div>
        <div class="dq-hero-stats" aria-label="Keunggulan Daqam Caffe">
            <div class="dq-hero-stat"><b>4</b><span>Asal biji premium</span></div>
            <div class="dq-hero-stat"><b>4</b><span>Metode penyeduhan</span></div>
            <div class="dq-hero-stat"><b>100%</b><span>Arabika Nusantara</span></div>
        </div>
    </div>
</section>

<section class="dq-section" id="biji" aria-labelledby="dqBeanTitle">
    <div class="dq-wrap">
        <div class="dq-center">
            <span class="dq-kicker">Dari kebun ke cangkir</span>
            <h2 class="dq-title" id="dqBeanTitle">Biji Kopi Premium Kami</h2>
            <p class="dq-lead">Setiap biji dipilih berdasarkan profil rasa dan karakter wilayah. Kami percaya kopi yang baik diawali dari cerita asalnya yang jujur.</p>
            <hr class="dq-divider">
        </div>
        <div class="row g-4">
            <?php foreach ($beans as $bean): ?>
            <div class="col-12 col-md-6 col-lg-3">
                <article class="dq-card dq-bean-card">
                    <img class="dq-bean-img" src="<?= base_url('/gambar/daqam/' . $bean['img']) ?>" alt="Biji kopi <?= e($bean['name']) ?> dari <?= e($bean['origin']) ?>" loading="lazy">
                    <span class="dq-kicker"><?= e($bean['origin']) ?></span>
                    <h3><?= e($bean['name']) ?></h3>
                    <p><?= e($bean['desc']) ?></p>
                    <dl class="dq-meta">
                        <dt>Ketinggian</dt><dd><?= e($bean['alt']) ?></dd>
                        <dt>Varietas</dt><dd><?= e($bean['variety']) ?></dd>
                        <dt>Proses</dt><dd><?= e($bean['process']) ?></dd>
                    </dl>
                    <div class="dq-tags">
                        <?php foreach (explode(',', $bean['notes']) as $note): ?>
                            <span class="dq-tag"><?= e(trim($note)) ?></span>
                        <?php endforeach; ?>
                    </div>
                </article>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="dq-section alt" id="menu" aria-labelledby="dqMenuTitle">
    <div class="dq-wrap">
        <div class="dq-center">
            <span class="dq-kicker">Minuman andalan</span>
            <h2 class="dq-title" id="dqMenuTitle">Menu Kopi Daqam</h2>
            <p class="dq-lead">Harga mengikuti data menu terkini. Pilih sesuai selera Anda — semuanya bisa diseduh sesuai metode favorit.</p>
            <hr class="dq-divider">
        </div>

        <div class="dq-filter" role="group" aria-label="Filter kategori menu">
            <button type="button" class="active" data-filter="all">Semua</button>
            <button type="button" data-filter="kopi">Kopi</button>
            <button type="button" data-filter="nonkopi">Non-Kopi</button>
        </div>

        <?php if (!$menuRows): ?>
            <div class="dq-card dq-center"><p class="mb-0">Menu belum tersedia. Silakan kunjungi kami atau cek kembali nanti.</p></div>
        <?php else: ?>
        <div class="row g-3">
            <?php foreach ($menuRows as $r):
                $slug = strtolower(preg_replace('/[^a-z0-9]/i', '', $r['category']));
            ?>
            <div class="col-12 col-md-6 col-lg-4">
                <article class="dq-card dq-menu-card" data-cat="<?= e($slug) ?>">
                    <div class="dq-menu-emoji" aria-hidden="true"><?= e($r['icon']) ?></div>
                    <div class="dq-menu-body">
                        <div class="dq-menu-top">
                            <span class="dq-menu-name"><?= e($r['name']) ?></span>
                            <span class="dq-menu-price"><?= (float)$r['price'] > 0 ? rupiah($r['price']) : 'Menyesuaikan' ?></span>
                        </div>
                        <div class="dq-menu-cat"><?= e($r['category']) ?></div>
                    </div>
                </article>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
</section>

<section class="dq-section" id="seduh" aria-labelledby="dqBrewTitle">
    <div class="dq-wrap">
        <div class="row align-items-center g-5">
            <div class="col-lg-5">
                <span class="dq-kicker">Oleh barista berpengalaman</span>
                <h2 class="dq-title" id="dqBrewTitle">Metode Penyeduhan</h2>
                <p class="dq-lead">Kami tidak sekadar menyeduh. Setiap metode dipilih untuk menghadirkan karakter terbaik dari biji yang Anda pesan.</p>
                <hr class="dq-divider">
                <img src="<?= base_url('/gambar/daqam/brewing.jpg') ?>" alt="Barista Daqam Caffe sedang menyeduh kopi" class="img-fluid rounded-4" loading="lazy">
            </div>
            <div class="col-lg-7">
                <div class="row g-3">
                    <?php foreach ($brews as $b): ?>
                    <div class="col-12 col-md-6">
                        <article class="dq-card dq-brew-card">
                            <div class="dq-step-no"><?= e($b['no']) ?></div>
                            <div class="dq-card-icon"><i class="bi <?= e($b['icon']) ?>"></i></div>
                            <h3><?= e($b['name']) ?></h3>
                            <p><?= e($b['desc']) ?></p>
                        </article>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
</section>

<section class="dq-section alt" id="ulasan" aria-labelledby="dqReviewTitle">
    <div class="dq-wrap">
        <div class="dq-center">
            <span class="dq-kicker">Kata mereka</span>
            <h2 class="dq-title" id="dqReviewTitle">Ulasan Pelanggan</h2>
            <p class="dq-lead">Cerita singkat dari mahasiswa, dosen, dan alumni yang menjadikan Daqam Caffe sebagai tempat berhenti sejenak.</p>
            <hr class="dq-divider">
        </div>
        <div class="row g-4">
            <?php foreach ($reviews as $rv): ?>
            <div class="col-12 col-md-4">
                <article class="dq-card dq-review-card">
                    <div class="dq-stars" aria-label="<?= (int)$rv['stars'] ?> dari 5 bintang"><?= str_repeat('★', (int)$rv['stars']) . str_repeat('☆', 5 - (int)$rv['stars']) ?></div>
                    <blockquote>“<?= e($rv['text']) ?>”</blockquote>
                    <div class="dq-review-author">
                        <span class="dq-avatar" aria-hidden="true"><?= e(mb_substr($rv['name'], 0, 1)) ?></span>
                        <div><b><?= e($rv['name']) ?></b><span><?= e($rv['role']) ?></span></div>
                    </div>
                </article>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="dq-section dq-contact" id="kontak" aria-labelledby="dqContactTitle">
    <div class="dq-wrap">
        <div class="dq-center mb-5">
            <span class="dq-kicker">Sampai jumpa</span>
            <h2 class="dq-title" id="dqContactTitle">Rencanakan Kunjungan Anda</h2>
            <p class="dq-lead">Kami berada di lingkungan kampus — mudah dijangkau sebelum kelas, selepas rapat, atau saat ingin jeda singkat.</p>
        </div>
        <div class="row g-4 align-items-stretch">
            <div class="col-12 col-lg-5">
                <div class="row g-3">
                    <div class="col-12">
                        <article class="dq-card">
                            <div class="dq-card-icon"><i class="bi bi-geo-alt"></i></div>
                            <h3>Alamat</h3>
                            <p>Kampus Universitas Muhammadiyah Gorontalo, Kota Gorontalo, Provinsi Gorontalo.</p>
                        </article>
                    </div>
                    <div class="col-12 col-sm-6">
                        <article class="dq-card">
                            <div class="dq-card-icon"><i class="bi bi-clock"></i></div>
                            <h3>Jam Buka</h3>
                            <p>Senin – Sabtu · 08.00 – 21.00 WITA<br>Minggu · 09.00 – 18.00 WITA</p>
                        </article>
                    </div>
                    <div class="col-12 col-sm-6">
                        <article class="dq-card">
                            <div class="dq-card-icon"><i class="bi bi-whatsapp"></i></div>
                            <h3>Hubungi Kami</h3>
                            <p><a href="https://wa.me/6281300000000" target="_blank" rel="noopener">0813-0000-0000</a><br><a href="mailto:daqamcaffe@umgo.ac.id">daqamcaffe@umgo.ac.id</a></p>
                        </article>
                    </div>
                </div>
            </div>
            <div class="col-12 col-lg-7">
                <div class="dq-map">
                    <div>
                        <i class="bi bi-map" aria-hidden="true"></i>
                        <div class="fw-bold mb-1">Daqam Caffe · Kampus UMGO</div>
                        <div class="small">Ganti peta ini dengan embed Google Maps saat alamat final tersedia.</div>
                        <a class="dq-btn dq-btn-primary mt-3" href="https://www.google.com/maps/search/?api=1&query=Universitas+Muhammadiyah+Gorontalo" target="_blank" rel="noopener"><i class="bi bi-navigation"></i> Buka Rute</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<div class="dq-footer-note">© <?= date('Y') ?> Daqam Caffe · Unit Usaha BUMK UMGO — kopi lokal, cerita lokal.</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
