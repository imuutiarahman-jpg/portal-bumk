<?php
/** Pita identitas Daqam Caffe — disertakan di semua halaman modul daqam. */
require_once __DIR__ . '/daqam_skin.php';
?>
<div class="dq-brandbar mb-4">
    <div class="dq-brandbar-photo" aria-hidden="true">
        <img src="<?= daqam_photo('signature.jpg') ?>" alt="">
    </div>
    <div class="dq-brandbar-body">
        <div class="dq-brandbar-mark"><i class="bi bi-cup-hot-fill"></i></div>
        <div>
            <div class="dq-kicker mb-0">Unit Usaha · BUMK UMGO</div>
            <div class="dq-brandbar-name">Daqam Caffe</div>
            <div class="dq-brandbar-tag">Kopi spesialti kampus · kopi lokal, cerita lokal</div>
        </div>
    </div>
    <div class="dq-brandbar-date"><i class="bi bi-calendar3"></i> <?= date('d F Y') ?></div>
</div>
