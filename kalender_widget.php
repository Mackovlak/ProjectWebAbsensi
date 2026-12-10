<?php
/**
 * ==========================================
 * WIDGET KALENDER (partial, bukan halaman)
 * ==========================================
 * Dipakai bersama oleh dashboard staff (mode pribadi) dan dashboard
 * supervisor/admin/owner (mode global). Sertakan dengan menyiapkan variabel
 * berikut lebih dulu, lalu `include 'kalender_widget.php';`
 *
 *   $kalender        (wajib) hasil bangunKalenderBulan()
 *   $kalender_global (opsional) true = tampilkan nama karyawan pada tiap izin
 *   $kalender_judul  (opsional) judul kartu
 *   $kalender_url    (opsional) halaman tujuan tombol navigasi bulan,
 *                    default halaman saat ini
 *   $kalender_query  (opsional) array parameter GET tambahan yang dipertahankan
 *                    saat pindah bulan (mis. ['cabang' => 3])
 */

if (!isset($kalender) || empty($kalender['minggu'])) {
    return;
}

$k_global = !empty($kalender_global);
$k_judul  = $kalender_judul ?? ($k_global ? 'Kalender Tim' : 'Kalender Saya');
$k_url    = $kalender_url ?? basename($_SERVER['PHP_SELF']);
$k_query  = $kalender_query ?? [];

// Navigasi bulan sebelumnya / berikutnya
$k_prev_ts = strtotime(sprintf('%04d-%02d-01 -1 month', $kalender['tahun'], $kalender['bulan']));
$k_next_ts = strtotime(sprintf('%04d-%02d-01 +1 month', $kalender['tahun'], $kalender['bulan']));

$k_link = function ($ts) use ($k_url, $k_query) {
    $q = array_merge($k_query, ['bulan' => date('n', $ts), 'tahun' => date('Y', $ts)]);
    return $k_url . '?' . http_build_query($q);
};
$k_link_ini = function () use ($k_url, $k_query) {
    $q = array_merge($k_query, ['bulan' => date('n'), 'tahun' => date('Y')]);
    return $k_url . '?' . http_build_query($q);
};
?>

<div class="bg-white dark:bg-slate-800 rounded-2xl border border-slate-200 dark:border-slate-700 shadow-sm overflow-hidden">

    <!-- Kepala kartu: judul + navigasi bulan -->
    <div class="px-5 sm:px-6 py-4 border-b border-slate-200 dark:border-slate-700 flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-3 min-w-0">
            <i class="ph-duotone ph-calendar-dots text-xl text-fuchsia-600 dark:text-fuchsia-400 shrink-0"></i>
            <div class="min-w-0">
                <h2 class="font-bold text-slate-800 dark:text-white truncate"><?php echo safe_output($k_judul); ?></h2>
                <p class="text-xs text-slate-400"><?php echo $kalender['label']; ?></p>
            </div>
        </div>

        <div class="flex items-center gap-1.5">
            <a href="<?php echo safe_output($k_link($k_prev_ts)); ?>"
               class="w-9 h-9 flex items-center justify-center rounded-lg text-slate-500 dark:text-slate-400 hover:bg-slate-100 dark:hover:bg-slate-700 border border-slate-200 dark:border-slate-600 transition-colors"
               title="Bulan sebelumnya">
                <i class="ph-bold ph-caret-left"></i>
            </a>
            <a href="<?php echo safe_output($k_link_ini()); ?>"
               class="px-3 h-9 flex items-center rounded-lg text-xs font-semibold text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-700 border border-slate-200 dark:border-slate-600 transition-colors">
                Hari Ini
            </a>
            <a href="<?php echo safe_output($k_link($k_next_ts)); ?>"
               class="w-9 h-9 flex items-center justify-center rounded-lg text-slate-500 dark:text-slate-400 hover:bg-slate-100 dark:hover:bg-slate-700 border border-slate-200 dark:border-slate-600 transition-colors"
               title="Bulan berikutnya">
                <i class="ph-bold ph-caret-right"></i>
            </a>
        </div>
    </div>

    <!-- Keterangan warna -->
    <div class="px-5 sm:px-6 py-3 border-b border-slate-100 dark:border-slate-700/60 flex flex-wrap gap-x-4 gap-y-2 text-[11px] font-medium text-slate-500 dark:text-slate-400">
        <span class="inline-flex items-center gap-1.5">
            <span class="w-3 h-3 rounded border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800"></span> Hari kerja
        </span>
        <span class="inline-flex items-center gap-1.5">
            <span class="w-3 h-3 rounded border border-amber-300 dark:border-amber-700 bg-amber-100 dark:bg-amber-900/40"></span> Hari lembur
        </span>
        <span class="inline-flex items-center gap-1.5">
            <span class="w-3 h-3 rounded border border-rose-300 dark:border-rose-700 bg-rose-100 dark:bg-rose-900/40"></span> Libur nasional
        </span>
        <span class="inline-flex items-center gap-1.5">
            <span class="w-3 h-3 rounded border border-slate-300 dark:border-slate-600 bg-slate-200 dark:bg-slate-700"></span> Libur mingguan
        </span>
        <span class="inline-flex items-center gap-1.5">
            <span class="w-3 h-3 rounded border border-violet-300 dark:border-violet-700 bg-violet-100 dark:bg-violet-900/40 flex items-center justify-center text-[8px]">🎂</span> Ulang tahun
        </span>
    </div>

    <?php
    // ------------------------------------------------------------------
    // Susun daftar kejadian per hari. Satu sumber data dipakai bersama oleh
    // chip di sel, popup (modal) detail hari, dan daftar agenda di bawah
    // kalender, supaya ketiganya selalu konsisten.
    // ------------------------------------------------------------------
    $k_depan = function ($nama) {
        return explode(' ', trim((string)$nama))[0];
    };
    $k_data = [];       // 'Y-m-d' => ['label' => ..., 'jenis_hari' => ..., 'events' => [...]]
    $k_chip = [];       // 'Y-m-d' => chip yang tampil di sel (maks 2 + sisa)

    foreach ($kalender['minggu'] as $baris) {
        foreach ($baris as $sel) {
            if ($sel === null) continue;

            $ev = [];

            if ($sel['libur']) {
                $ev[] = [
                    'judul'   => $sel['libur']['nama'],
                    'badge'   => $sel['libur']['jenis'],
                    'badge_k' => 'bg-rose-100 text-rose-700 border-rose-200 dark:bg-rose-900/30 dark:text-rose-400 dark:border-rose-800/50',
                    'catatan' => !empty($sel['libur']['perlu_verifikasi']) ? 'Perlu verifikasi SKB' : '',
                    'aksen'   => 'bg-rose-500',
                    'chip'    => $sel['libur']['nama'],
                    'chip_k'  => 'bg-rose-100 text-rose-700 border-rose-200 dark:bg-rose-900/30 dark:text-rose-400 dark:border-rose-800/50',
                ];
            }

            if ($sel['jenis'] === 'overtime') {
                $ev[] = [
                    'judul'   => 'Hari lembur',
                    'sub'     => 'Hari kerja tambahan (jam mengikuti durasi aktual)',
                    'aksen'   => 'bg-amber-500',
                ];
            }

            // Absensi pribadi: hanya terisi untuk pemilik kalender (lihat bangunKalenderBulan)
            if ($sel['absensi']) {
                $a   = $sel['absensi'];
                $ket = $a['keterangan'] ?: '-';
                $telat = $a['status_masuk'] === 'Terlambat';
                $hadir = ($ket === 'Hadir' || $ket === 'Dinas Luar');
                $warna = $hadir
                    ? ($telat
                        ? 'bg-amber-100 text-amber-700 border-amber-200 dark:bg-amber-900/40 dark:text-amber-300 dark:border-amber-800/50'
                        : 'bg-emerald-100 text-emerald-700 border-emerald-200 dark:bg-emerald-900/40 dark:text-emerald-300 dark:border-emerald-800/50')
                    : 'bg-slate-100 text-slate-600 border-slate-200 dark:bg-slate-700 dark:text-slate-300 dark:border-slate-600';

                $jam = [];
                if ($a['jam_masuk'])  $jam[] = 'Masuk ' . substr($a['jam_masuk'], 0, 5);
                if (!empty($a['jam_pulang'])) $jam[] = 'Pulang ' . substr($a['jam_pulang'], 0, 5);

                $ev[] = [
                    'judul'   => 'Absensi: ' . $ket,
                    'sub'     => implode(' · ', $jam),
                    'badge'   => $telat ? 'Terlambat' : '',
                    'badge_k' => 'bg-amber-100 text-amber-700 border-amber-200 dark:bg-amber-900/30 dark:text-amber-400 dark:border-amber-800/50',
                    'aksen'   => $hadir ? ($telat ? 'bg-amber-500' : 'bg-emerald-500') : 'bg-slate-400',
                    'chip'    => $a['jam_masuk'] ? substr($a['jam_masuk'], 0, 5) : $ket,
                    'chip_k'  => $warna,
                ];
            }

            foreach ($sel['izin'] as $iz) {
                $milik = !empty($iz['milik_sendiri']);
                $siapa = $milik ? 'Anda' : $iz['nama_karyawan'];
                $pending = $iz['status'] === 'Pending';
                $ev[] = [
                    'judul'   => $k_global ? $siapa . ' - ' . $iz['jenis'] : $iz['jenis'],
                    'sub'     => $iz['rentang'] ?? '',
                    'badge'   => $iz['status'],
                    'badge_k' => badgeStatusIzin($iz['status']),
                    'catatan' => $iz['keperluan'] ?? '',
                    'aksen'   => 'bg-fuchsia-500',
                    'chip'    => $k_global ? ($milik ? 'Anda' : $k_depan($iz['nama_karyawan'])) : $iz['jenis'],
                    'chip_k'  => badgeJenisIzin($iz['jenis']) . ($pending ? ' opacity-60 border-dashed' : '') . ($milik ? ' ring-1 ring-inset ring-current' : ''),
                    'chip_t'  => ($k_global ? $siapa . ' - ' : '') . $iz['jenis'] . ' (' . $iz['status'] . ')',
                ];
            }

            foreach ($sel['ulang_tahun'] as $ultah) {
                $ev[] = [
                    'judul'   => 'Ulang tahun ' . $ultah['nama_karyawan'],
                    'badge'   => '🎂 Ulang Tahun',
                    'badge_k' => 'bg-violet-100 text-violet-700 border-violet-200 dark:bg-violet-900/30 dark:text-violet-400 dark:border-violet-800/50',
                    'aksen'   => 'bg-violet-500',
                    'chip'    => '🎂 ' . $k_depan($ultah['nama_karyawan']),
                    'chip_k'  => 'bg-violet-100 text-violet-700 border-violet-200 dark:bg-violet-900/30 dark:text-violet-400 dark:border-violet-800/50',
                ];
            }

            $ts = strtotime($sel['tanggal']);
            $k_data[$sel['tanggal']] = [
                'label'  => KALENDER_NAMA_HARI[(int)date('N', $ts)] . ', ' . date('j', $ts) . ' '
                            . KALENDER_NAMA_BULAN[(int)date('n', $ts)] . ' ' . date('Y', $ts),
                'hari'   => ['kerja' => 'Hari kerja', 'overtime' => 'Hari lembur', 'libur_nasional' => 'Libur nasional', 'libur' => 'Libur mingguan'][$sel['jenis']] ?? '',
                'events' => $ev,
            ];
            $k_chip[$sel['tanggal']] = array_values(array_filter($ev, function ($e) { return !empty($e['chip']); }));
        }
    }

    // Tanggal terpilih awal: hari ini bila ada di bulan yang tampil, selain itu tanggal 1.
    $k_awal_pilih = isset($k_data[date('Y-m-d')])
        ? date('Y-m-d')
        : sprintf('%04d-%02d-01', $kalender['tahun'], $kalender['bulan']);
    ?>

    <!-- Grid kalender -->
    <div class="p-3 sm:p-4 overflow-x-auto">
        <div class="min-w-[560px]" id="kal-grid">
            <!-- Nama hari -->
            <div class="grid grid-cols-7 gap-1.5 mb-1.5">
                <?php foreach (KALENDER_NAMA_HARI as $n => $nama): ?>
                    <div class="text-center text-[10px] sm:text-[11px] font-bold uppercase tracking-wider py-1.5
                                <?php echo $n === 7 ? 'text-rose-400' : ($n === 6 ? 'text-amber-500' : 'text-slate-400'); ?>">
                        <?php echo substr($nama, 0, 3); ?>
                    </div>
                <?php endforeach; ?>
            </div>

            <!-- Sel tanggal -->
            <?php foreach ($kalender['minggu'] as $baris): ?>
                <div class="grid grid-cols-7 gap-1.5 mb-1.5">
                    <?php foreach ($baris as $sel): ?>
                        <?php if ($sel === null): ?>
                            <div class="min-h-[76px] rounded-lg bg-transparent"></div>
                        <?php else: ?>
                            <?php
                                $tgl        = $sel['tanggal'];
                                $kelas_sel  = warnaSelKalender($sel['jenis']);
                                $ring       = $sel['hari_ini'] ? ' ring-2 ring-fuchsia-500 ring-offset-1 dark:ring-offset-slate-800' : '';
                                $chips      = $k_chip[$tgl];
                                $chip_tampil = array_slice($chips, 0, 2);
                                $chip_sisa   = count($chips) - count($chip_tampil);
                            ?>
                            <button type="button"
                                    data-tanggal="<?php echo $tgl; ?>"
                                    aria-label="<?php echo safe_output($k_data[$tgl]['label'] . ($chips ? ', ' . count($chips) . ' agenda' : ', tidak ada agenda')); ?>"
                                    class="kal-sel-btn min-h-[76px] w-full text-left rounded-lg border p-1.5 flex flex-col gap-1 cursor-pointer transition-shadow hover:shadow-md focus:outline-none focus-visible:outline focus-visible:outline-2 focus-visible:outline-indigo-500 <?php echo $kelas_sel . $ring; ?>">

                                <span class="flex items-start justify-between gap-1 w-full">
                                    <span class="text-xs font-bold <?php echo $sel['hari_ini'] ? 'text-fuchsia-600 dark:text-fuchsia-400' : 'text-slate-600 dark:text-slate-300'; ?>">
                                        <?php echo $sel['hari_ke']; ?>
                                    </span>
                                    <?php if ($sel['jenis'] === 'overtime'): ?>
                                        <i class="ph-bold ph-hourglass-high text-[10px] text-amber-500"></i>
                                    <?php elseif ($sel['libur']): ?>
                                        <i class="ph-fill ph-star text-[10px] text-rose-500"></i>
                                    <?php endif; ?>
                                </span>

                                <?php foreach ($chip_tampil as $c): ?>
                                    <span class="text-[9px] leading-tight font-semibold px-1.5 py-0.5 rounded border truncate block w-full <?php echo $c['chip_k']; ?>"
                                          title="<?php echo safe_output($c['chip_t'] ?? $c['judul']); ?>">
                                        <?php echo safe_output($c['chip']); ?>
                                    </span>
                                <?php endforeach; ?>

                                <?php if ($chip_sisa > 0): ?>
                                    <span class="text-[9px] font-bold text-indigo-500 dark:text-indigo-400">+<?php echo $chip_sisa; ?> lagi</span>
                                <?php endif; ?>
                            </button>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- Agenda hari terpilih (hanya hari yang dipilih, bukan satu bulan) -->
    <div class="px-5 sm:px-6 py-4 border-t border-slate-200 dark:border-slate-700 bg-slate-50/60 dark:bg-slate-800/40" aria-live="polite">
        <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 mb-3">
            <p class="text-[11px] font-bold text-slate-400 uppercase tracking-widest">Agenda <span id="kal-agenda-label"></span></p>
            <p class="text-[11px] font-semibold text-slate-400" id="kal-agenda-hari"></p>
        </div>
        <div id="kal-agenda-list" class="space-y-2 max-h-64 overflow-y-auto pr-1"></div>
    </div>
</div>

<!-- Popup detail hari: muncul saat tanggal dipilih, memuat semua kejadian hari itu -->
<div id="kal-modal" class="hidden fixed inset-0 z-[100] items-end sm:items-center justify-center p-0 sm:p-4" role="dialog" aria-modal="true" aria-labelledby="kal-modal-judul">
    <div class="absolute inset-0 bg-slate-900/50 backdrop-blur-sm" data-kal-tutup></div>
    <div class="relative w-full sm:max-w-md max-h-[85vh] flex flex-col bg-white dark:bg-slate-800 rounded-t-2xl sm:rounded-2xl border border-slate-200 dark:border-slate-700 shadow-2xl">
        <div class="px-5 py-4 border-b border-slate-200 dark:border-slate-700 flex items-start justify-between gap-3">
            <div class="min-w-0">
                <h3 id="kal-modal-judul" class="font-bold text-slate-800 dark:text-white"></h3>
                <p id="kal-modal-sub" class="text-xs text-slate-400 mt-0.5"></p>
            </div>
            <button type="button" id="kal-modal-x" data-kal-tutup
                    class="w-8 h-8 shrink-0 flex items-center justify-center rounded-lg text-slate-400 hover:text-slate-600 hover:bg-slate-100 dark:hover:bg-slate-700 transition-colors"
                    aria-label="Tutup">
                <i class="ph-bold ph-x"></i>
            </button>
        </div>
        <div id="kal-modal-list" class="p-4 space-y-2 overflow-y-auto"></div>
    </div>
</div>

<style>
    .kal-sel-btn.kal-dipilih { outline: 2px solid #6366f1; outline-offset: 1px; }
</style>

<script>
(function () {
    const DATA = <?php echo json_encode($k_data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    let terpilih = <?php echo json_encode($k_awal_pilih); ?>;

    const $ = (id) => document.getElementById(id);
    const modal = $('kal-modal');
    let pemicu = null;

    function el(tag, kelas, teks) {
        const e = document.createElement(tag);
        if (kelas) e.className = kelas;
        if (teks !== undefined && teks !== '') e.textContent = teks;
        return e;
    }

    // Satu baris kejadian; dipakai di popup maupun agenda bawah.
    function barisEvent(ev) {
        const row = el('div', 'flex items-stretch gap-3 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800/60 p-3');
        row.appendChild(el('span', 'w-1 shrink-0 rounded-full ' + (ev.aksen || 'bg-slate-300')));
        const isi = el('div', 'min-w-0 flex-1');
        const atas = el('div', 'flex flex-wrap items-center gap-1.5');
        atas.appendChild(el('p', 'text-sm font-semibold text-slate-800 dark:text-white break-words', ev.judul));
        if (ev.badge) {
            atas.appendChild(el('span', 'text-[9px] font-bold px-1.5 py-0.5 rounded border uppercase ' + (ev.badge_k || ''), ev.badge));
        }
        isi.appendChild(atas);
        if (ev.sub)     isi.appendChild(el('p', 'text-xs text-slate-500 dark:text-slate-400 mt-0.5', ev.sub));
        if (ev.catatan) isi.appendChild(el('p', 'text-xs text-slate-400 mt-0.5 break-words', ev.catatan));
        row.appendChild(isi);
        return row;
    }

    function isiDaftar(wadah, events, kosongTeks) {
        wadah.replaceChildren();
        if (!events.length) {
            wadah.appendChild(el('p', 'text-sm text-slate-400 py-2', kosongTeks));
            return;
        }
        events.forEach((ev) => wadah.appendChild(barisEvent(ev)));
    }

    function tampilkanAgenda() {
        const d = DATA[terpilih];
        if (!d) return;
        $('kal-agenda-label').textContent = d.label;
        $('kal-agenda-hari').textContent = d.hari;
        isiDaftar($('kal-agenda-list'), d.events, 'Tidak ada agenda pada tanggal ini.');
    }

    function tandaiSel() {
        document.querySelectorAll('.kal-sel-btn').forEach((b) => {
            const aktif = b.dataset.tanggal === terpilih;
            b.classList.toggle('kal-dipilih', aktif);
            b.setAttribute('aria-pressed', aktif ? 'true' : 'false');
        });
    }

    function bukaModal(tgl, tombol) {
        const d = DATA[tgl];
        pemicu = tombol;
        $('kal-modal-judul').textContent = d.label;
        $('kal-modal-sub').textContent = d.hari + ' · ' + d.events.length + ' agenda';
        isiDaftar($('kal-modal-list'), d.events, '');
        modal.classList.remove('hidden');
        modal.classList.add('flex');
        document.documentElement.classList.add('overflow-hidden');
        $('kal-modal-x').focus();
    }

    function tutupModal() {
        if (modal.classList.contains('hidden')) return;
        modal.classList.add('hidden');
        modal.classList.remove('flex');
        document.documentElement.classList.remove('overflow-hidden');
        if (pemicu) pemicu.focus();
    }

    document.querySelectorAll('.kal-sel-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
            terpilih = btn.dataset.tanggal;
            tandaiSel();
            tampilkanAgenda();
            // Popup hanya bila hari itu memang punya agenda; hari kosong cukup ditandai.
            if (DATA[terpilih] && DATA[terpilih].events.length) bukaModal(terpilih, btn);
        });
    });

    modal.addEventListener('click', (e) => {
        if (e.target.closest('[data-kal-tutup]')) tutupModal();
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') tutupModal();
    });

    tandaiSel();
    tampilkanAgenda();
})();
</script>
