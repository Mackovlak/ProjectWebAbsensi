<?php
require 'config.php';
require_once 'attendance_capture.php';
require_once 'attendance_face.php';

header('Content-Type: application/json; charset=utf-8');
error_reporting(E_ALL);
ini_set('display_errors', 0);

function outputJSON($data) {
    if (ob_get_length()) ob_clean();
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// Dipakai di 2 titik validasi GPS (masuk Hadir, dan pulang termasuk pulang-tanpa-masuk) supaya
// definisi "lokasi tidak valid" tidak bisa diam-diam berbeda antar titik.
function lokasiTidakValid(array $validasi_lokasi, bool $is_onsite_karyawan) {
    return !$is_onsite_karyawan && !$validasi_lokasi['valid'] && !isset($validasi_lokasi['bypass']);
}

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        outputJSON(['success' => false, 'message' => 'Gunakan POST.']);
    }
    // Sama seperti verify_attendance_face.php - dicek manual (bukan lewat
    // verifyCSRFToken() global) karena endpoint ini harus selalu balas JSON,
    // sedangkan verifyCSRFToken() mati dengan teks polos.
    $csrf = $_POST['csrf_token'] ?? null;
    if (!is_string($csrf) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $csrf)) {
        http_response_code(403);
        outputJSON(['success' => false, 'message' => 'Sesi tidak valid. Muat ulang halaman absensi.']);
    }
    foreach (['id_karyawan', 'lokasi', 'keterangan', 'alasan', 'alasan_pulang', 'alasan_pulang_cepat'] as $field) {
        if (isset($_POST[$field]) && !is_string($_POST[$field])) {
            outputJSON(['success' => false, 'message' => 'Format permintaan tidak valid.']);
        }
    }
    $cek_awal = ($_POST['cek_awal'] ?? null) === 'true';
    // Cek awal tidak menulis apa pun, jadi tidak ikut batas 5 detik absen. Tapi
    // endpoint ini membuka status karyawan mana pun (id datang dari URL/QR, bukan
    // sesi login), jadi tetap dibatasi sendiri supaya tidak bisa dipakai menyapu
    // status tanpa batas. Alur normal hanya butuh beberapa cek berselang detik.
    $rate_check = $cek_awal ? checkRateLimit('absen_cek', 1) : checkRateLimit('absen', 5);
    if (!$rate_check['allowed']) {
        outputJSON([
            'success' => false,
            'message' => $cek_awal
                ? 'Terlalu cepat. Tunggu sebentar lalu coba lagi.'
                : 'Tunggu ' . $rate_check['remaining'] . ' detik untuk absen lagi.'
        ]);
    }

    $id_karyawan = isset($_POST['id_karyawan']) ? sanitizeInput($_POST['id_karyawan']) : '';
    $lokasi = isset($_POST['lokasi']) ? sanitizeInput($_POST['lokasi']) : 'Lokasi tidak terdeteksi';
    // Akurasi GPS (meter) dari GeolocationCoordinates.accuracy - dipakai sebagai
    // toleransi jarak di validateLokasiAbsen(), bukan sumber kebenaran lokasi
    // itu sendiri. filter_var menolak nilai non-numerik dari klien nakal.
    $akurasi_lokasi = isset($_POST['akurasi_lokasi']) ? filter_var($_POST['akurasi_lokasi'], FILTER_VALIDATE_FLOAT) : false;
    if ($akurasi_lokasi === false) $akurasi_lokasi = null;
    $keterangan_param = isset($_POST['keterangan']) ? sanitizeInput($_POST['keterangan']) : '';
    $is_dinas_luar = isset($_POST['is_dinas_luar']) && $_POST['is_dinas_luar'] === 'true';
    
    // Never trust a confidence score or verified flag from the browser.
    $face_confidence = null;
    $face_verified = 0;
    
    $MIN_FACE_CONFIDENCE = ATTENDANCE_FACE_MIN_CONFIDENCE;
    
    $tanggal = date('Y-m-d');
    $waktu = date('H:i:s');

    $response = ['success' => false, 'message' => 'Terjadi kesalahan.'];

    if (empty($id_karyawan)) {
        outputJSON(['success' => false, 'message' => 'ID Karyawan tidak boleh kosong.']);
    }

    if (!validateIDKaryawan($id_karyawan)) {
        outputJSON(['success' => false, 'message' => 'Format ID Karyawan tidak valid.']);
    }
    if (!in_array($keterangan_param, ['Hadir', 'pulang', 'OFF', 'Sakit', 'Cuti', 'Alpha'], true)) {
        outputJSON(['success' => false, 'message' => 'Jenis absensi tidak valid.']);
    }
    if ($cek_awal && !in_array($keterangan_param, ['Hadir', 'pulang'], true)) {
        outputJSON(['success' => false, 'message' => 'Jenis absensi tidak valid.']);
    }

    // Get karyawan data
    $stmt = $conn->prepare("SELECT k.id, k.id_cabang, k.mode_absen, u.face_descriptor FROM karyawan k LEFT JOIN users u ON k.id_karyawan = u.id_karyawan WHERE k.id_karyawan = ? AND k.status = 'aktif' AND (u.id IS NULL OR u.is_active = 1)");
    $stmt->bind_param("s", $id_karyawan);
    $stmt->execute();
    $result_karyawan = $stmt->get_result();

    if ($result_karyawan->num_rows == 0) {
        $stmt->close();
        outputJSON(['success' => false, 'message' => 'ID Karyawan tidak ditemukan.']);
    }

    $karyawan_data = $result_karyawan->fetch_assoc();
    $id_cabang = $karyawan_data['id_cabang'];
    $has_registered_face = !empty($karyawan_data['face_descriptor']);
    // Karyawan onsite (kerja lapangan/berpindah, ditandai admin lewat
    // data_karyawan.php) lolos validasi radius lokasi cabang untuk semua
    // check-in Hadir hari ini - GPS tetap dikirim & disimpan (lokasi_masuk/
    // lokasi_pulang) untuk jejak audit, hanya pengecekan jaraknya yang dilewati.
    $is_onsite_karyawan = ($karyawan_data['mode_absen'] ?? 'tetap') === 'onsite';
    $stmt->close();

    // Pengajuan Dinas Luar yang sudah disetujui supervisor/admin untuk hari ini.
    // Bila ada, karyawan tidak perlu lagi mengajukan dinas dadakan: validasi
    // lokasi dilewati dan absensi langsung tercatat sebagai 'Dinas Luar'.
    $izin_dinas_hari_ini = getIzinDinasDisetujui($conn, $id_karyawan, $tanggal);
    if ($izin_dinas_hari_ini) {
        $is_dinas_luar = true;
    }

    // Pengajuan Cuti/Izin setengah hari yang sudah disetujui untuk hari ini.
    // Karyawan tetap absen (wajah + GPS seperti biasa); yang berubah:
    //  - 'Masuk Siang' : tidak dihitung Terlambat
    //  - 'Pulang Awal' : tidak butuh izin pulang cepat
    // dan baris absensinya ditandai setengah hari supaya slip gaji
    // menghitungnya 0,5 hadir (lihat slip_gaji_process.php).
    $izin_setengah_hari_ini = getIzinSetengahHariDisetujui($conn, $id_karyawan, $tanggal);

    // ========== PERBAIKAN: VALIDASI HANYA UNTUK "HADIR" ==========
    // Validasi GPS dan Face HANYA untuk keterangan "Hadir"
    if ($keterangan_param === 'Hadir') {
        
        // 0. CEK REGISTRASI WAJAH (WAJIB untuk Hadir)
        if (!$has_registered_face) {
            outputJSON([
                'success' => false,
                'message' => '❌ Registrasi Wajah Diperlukan!<br><br>Untuk absensi <strong>HADIR</strong>, Anda wajib melakukan registrasi wajah terlebih dahulu melalui menu profile/akun Anda.',
                'type' => 'face_registration_required'
            ]);
        }
        
        // 1. VALIDASI LOKASI GPS (wajib untuk Hadir, kecuali request Dinas Luar atau karyawan onsite)
        $validasi_lokasi = validateLokasiAbsen($lokasi, $id_karyawan, $conn, $akurasi_lokasi);
        if (!$is_dinas_luar && lokasiTidakValid($validasi_lokasi, $is_onsite_karyawan)) {
            outputJSON([
                'success' => false,
                'message' => $validasi_lokasi['message'],
                'jarak' => $validasi_lokasi['jarak'],
                'radius' => $validasi_lokasi['radius'],
                'dinas_luar_available' => isset($validasi_lokasi['toleransi']),
                'type' => 'location_error'
            ]);
        }
        
    }

    // Cek duplikasi
    $time_threshold = date('Y-m-d H:i:s', strtotime('-10 seconds'));
    $stmt_duplicate = $conn->prepare("SELECT id FROM absensi WHERE id_karyawan = ? AND tanggal = ? AND created_at > ?");
    $stmt_duplicate->bind_param("sss", $id_karyawan, $tanggal, $time_threshold);
    $stmt_duplicate->execute();
    if ($stmt_duplicate->get_result()->num_rows > 0) {
        $stmt_duplicate->close();
        outputJSON(['success' => false, 'message' => 'Absensi sedang diproses. Mohon tunggu.']);
    }
    $stmt_duplicate->close();

    // Cek status absensi hari ini
    $stmt_check = $conn->prepare("SELECT id, jam_masuk, jam_pulang, keterangan, izin_pulang_cepat, alasan_pulang_cepat FROM absensi WHERE id_karyawan = ? AND tanggal = ?");
    $stmt_check->bind_param("ss", $id_karyawan, $tanggal);
    $stmt_check->execute();
    $result_check = $stmt_check->get_result();
    $attendance_row = $result_check->fetch_assoc();
    $row_ada = (bool)$attendance_row;
    $data_absen = $attendance_row;

    // Kiosk membiarkan Masuk dan Pulang dipilih bebas (bukan otomatis dari
    // state) - klik "Absen Pulang" mengirim aksi=pulang secara eksplisit,
    // supaya bisa dibedakan dari submit Masuk walau belum ada baris sama
    // sekali hari ini (skenario lupa absen masuk - lihat cabang !$row_ada
    // di bawah, yang tetap mewajibkan verifikasi wajah lewat token yang
    // sama seperti Pulang normal).
    $aksi_pulang = isset($_POST['aksi']) && $_POST['aksi'] === 'pulang';
    $is_absen_pulang = $row_ada || $aksi_pulang;
    if ($cek_awal && ($keterangan_param === 'pulang') !== $is_absen_pulang) {
        outputJSON(['success' => false, 'message' => 'Status absensi berubah. Muat ulang halaman absensi.']);
    }

    $is_hadir_masuk = ($attendance_row['keterangan'] ?? null) === 'Hadir';
    $is_dinas_luar_status = ($attendance_row['keterangan'] ?? null) === 'Dinas Luar';
    $dinas_pulang_dadakan = false;
    $alasan_pulang = null;
    if ($is_absen_pulang) {
        if ($row_ada && !empty($attendance_row['jam_pulang']) && $attendance_row['jam_pulang'] !== '00:00:00') {
            outputJSON(['success' => false, 'message' => 'Anda sudah absen pulang hari ini.']);
        }
        if (($attendance_row['keterangan'] ?? null) === 'Pending Dinas') {
            outputJSON(['success' => false, 'message' => 'Absensi masuk Anda masih menunggu persetujuan Dinas Luar. Harap tunggu Admin menyetujui, atau periksa kembali statusnya.']);
        }
        if (!$row_ada) {
            $alasan_tidak_masuk = sanitizeInput($_POST['alasan'] ?? '');
            if (strlen($alasan_tidak_masuk) < 5) {
                outputJSON([
                    'success' => false,
                    'message' => 'Mohon isi alasan kenapa belum absen masuk hari ini (minimal 5 karakter).',
                    'type' => 'alasan_required'
                ]);
            }
        }

        $alasan_pulang = isset($_POST['alasan_pulang']) ? sanitizeInput($_POST['alasan_pulang']) : null;
        if (!$row_ada || $is_hadir_masuk) {
            $validasi_lokasi = validateLokasiAbsen($lokasi, $id_karyawan, $conn, $akurasi_lokasi);
            $lokasi_pulang_invalid = lokasiTidakValid($validasi_lokasi, $is_onsite_karyawan);
            if ($lokasi_pulang_invalid && (!$row_ada || !$is_dinas_luar)) {
                outputJSON([
                    'success' => false,
                    'message' => $validasi_lokasi['message'],
                    'jarak' => $validasi_lokasi['jarak'],
                    'radius' => $validasi_lokasi['radius'],
                    'dinas_luar_available' => $row_ada && isset($validasi_lokasi['toleransi']),
                    'type' => 'location_error'
                ]);
            }

            // Checkout dadakan tetap tercatat dan masuk antrean tinjau.
            $dinas_pulang_dadakan = $lokasi_pulang_invalid && $is_dinas_luar && !$izin_dinas_hari_ini;
            if ($dinas_pulang_dadakan && (!$alasan_pulang || strlen($alasan_pulang) < 5)) {
                outputJSON([
                    'success' => false,
                    'message' => 'Mohon isi alasan sedang dinas luar saat pulang (minimal 5 karakter).',
                    'type' => 'alasan_required'
                ]);
            }
        }
    }

    // ============== PULANG CEPAT =================
    // Absen pulang sebelum jam pulang shift TIDAK lagi diblokir menunggu ACC
    // (lihat jamPulangCepatPerluTinjau() di izin_functions.php): cukup alasan,
    // lalu absen pulang tercatat dan baris ini masuk antrean tinjau. Dicek di
    // sini - SEBELUM token verifikasi wajah dikonsumsi - supaya kalau alasan
    // belum terisi, kiosk bisa memintanya tanpa token wajah ikut hangus.
    // Pengajuan Pending dari tombol "Izin Pulang Cepat" (proses_pulang_cepat.php)
    // sudah membawa alasan, jadi tidak perlu diisi ulang.
    $pulang_cepat_target = null;
    $alasan_pulang_cepat_baru = null;
    if ($row_ada && $is_absen_pulang && (empty($attendance_row['jam_pulang']) || $attendance_row['jam_pulang'] === '00:00:00')) {
        $pulang_cepat_target = jamPulangCepatPerluTinjau($conn, $attendance_row, $id_cabang, $tanggal, $waktu, $izin_setengah_hari_ini);
    }
    if ($pulang_cepat_target !== null) {
        $alasan_post = isset($_POST['alasan_pulang_cepat']) ? sanitizeInput($_POST['alasan_pulang_cepat']) : '';
        $sudah_ada_alasan = $attendance_row['izin_pulang_cepat'] === 'Pending' && !empty($attendance_row['alasan_pulang_cepat']);
        if ($alasan_post !== '' && mb_strlen($alasan_post) >= 5) {
            $alasan_pulang_cepat_baru = mb_substr($alasan_post, 0, 255);
        } elseif (!$sudah_ada_alasan) {
            outputJSON([
                'success' => false,
                'message' => 'Anda absen pulang sebelum jam pulang shift (' . date('H:i', strtotime($pulang_cepat_target)) . '). Mohon isi alasan pulang cepat (minimal 5 karakter).',
                'jam_pulang_shift' => date('H:i', strtotime($pulang_cepat_target)),
                'type' => 'alasan_pulang_cepat_required'
            ]);
        }
    }

    $needs_face = $is_absen_pulang
        ? (!$row_ada || $is_hadir_masuk || $is_dinas_luar_status)
        : ($keterangan_param === 'Hadir' || $is_dinas_luar || $izin_dinas_hari_ini);
    // Kiosk meminta detail yang diperlukan dulu. Permintaan akhir mengulang
    // validasi di atas sebelum memakai token wajah atau menulis absensi.
    if ($cek_awal) {
        if ($needs_face && !$has_registered_face) {
            outputJSON(['success' => false, 'message' => 'Registrasi wajah diperlukan. Silakan daftarkan wajah terlebih dahulu.']);
        }
        outputJSON(['success' => true, 'needs_face' => $needs_face]);
    }

    // Dinas Luar dadakan saat MASUK: foto bukti wajib divalidasi di server (JS
    // kiosk hanya pengaman UX). Dicek SEBELUM token wajah dikonsumsi supaya
    // karyawan tidak perlu scan wajah ulang. Dinas yang sudah disetujui
    // ($izin_dinas_hari_ini) tidak butuh foto lagi.
    if (!$is_absen_pulang && $keterangan_param === 'Hadir' && $is_dinas_luar && !$izin_dinas_hari_ini) {
        $bukti = $_FILES['foto_bukti'] ?? null;
        $bukti_ext = $bukti ? strtolower(pathinfo((string)$bukti['name'], PATHINFO_EXTENSION)) : '';
        $bukti_valid = $bukti
            && $bukti['error'] === UPLOAD_ERR_OK
            && $bukti['size'] > 0
            && $bukti['size'] <= 6 * 1024 * 1024
            && in_array($bukti_ext, ['jpg', 'jpeg', 'png'], true)
            && @getimagesize($bukti['tmp_name']) !== false;
        if (!$bukti_valid) {
            outputJSON([
                'success' => false,
                'message' => 'Foto bukti dinas luar wajib diunggah (JPG/PNG, maks. 6MB).',
                'type' => 'foto_bukti_required'
            ]);
        }
    }

    $capture_ready = attendanceCaptureReady($conn);
    $capture_bytes = null;
    if ($needs_face) {
        $context = attendanceFaceContext($id_karyawan, $row_ada ? $attendance_row : null, $karyawan_data['face_descriptor'], $tanggal, $is_absen_pulang ? 'pulang' : 'masuk');
        $verified = attendanceFaceConsumeToken($_SESSION, 'attendance_face_receipts', $_POST['verification_token'] ?? null, $context);
        $capture_bytes = readAttendanceCapture($_FILES['foto_capture'] ?? null);
        if (!hash_equals($verified['photo_hash'], hash('sha256', $capture_bytes))) {
            throw new RuntimeException('Foto berbeda dari verifikasi. Silakan verifikasi ulang.');
        }
        $face_confidence = $verified['confidence'];
        $face_verified = 1;
    }

    // ============== SAKIT / CUTI: rute lewat pengajuan_izin ==============
    // Dulu keterangan ini langsung diinsert ke absensi (auto-approved, tanpa
    // potong kuota). Sekarang dibuat sebagai pengajuan Pending yang tunduk
    // pada kuota tahunan (izinPotongKuota) dan butuh persetujuan atasan,
    // sama seperti Dinas Luar dadakan - supaya kedua sistem tetap konsisten
    // dan bisa dipantau lewat satu layar (kelola_pengajuan_izin.php).
    if (!$is_dinas_luar && !$izin_dinas_hari_ini && in_array($keterangan_param, ['Sakit', 'Cuti'], true)) {
        $stmt_check->close();

        if ($is_absen_pulang) {
            outputJSON(['success' => false, 'message' => 'Anda sudah tercatat absen hari ini.']);
        }

        $alasan_izin = isset($_POST['alasan']) ? sanitizeInput($_POST['alasan']) : '';
        if (strlen($alasan_izin) < 5) {
            outputJSON(['success' => false, 'message' => 'Alasan wajib diisi minimal 5 karakter.']);
        }

        // Hanya deteksi kehadiran foto di sini (belum divalidasi/dipindah), supaya
        // Sakit + bukti bisa dibebaskan dari kuota SEBELUM cek kuota di bawah.
        $ada_bukti_izin = isset($_FILES['foto_bukti']) && $_FILES['foto_bukti']['error'] == 0 && $_FILES['foto_bukti']['size'] > 0;

        $bentrok = cekTumpangTindihIzin($conn, $id_karyawan, $tanggal, $tanggal);
        if ($bentrok) {
            outputJSON(['success' => false, 'message' => "Anda sudah punya pengajuan {$bentrok['jenis']} ({$bentrok['status']}) yang mencakup hari ini."]);
        }

        $rincian = hitungHariIzin($conn, $id_karyawan, $tanggal, $tanggal);
        if ($rincian['hari_efektif'] < 1) {
            outputJSON(['success' => false, 'message' => 'Hari ini bukan hari kerja efektif, sehingga tidak perlu mengajukan izin.']);
        }

        $potong_kuota = izinPotongKuota($keterangan_param, $ada_bukti_izin) ? 1 : 0;
        if ($potong_kuota) {
            $kuota = getRingkasanKuotaIzin($conn, $id_karyawan, (int)date('Y'));
            if ($rincian['hari_efektif'] > $kuota['tersedia']) {
                outputJSON(['success' => false, 'message' => "Kuota izin/cuti tahun ini sudah habis (sisa {$kuota['tersedia']} dari {$kuota['jatah']} hari). Lampirkan surat dokter agar Sakit tidak memotong kuota."]);
            }
        }

        // Validasi tegas (bukan dilewati diam-diam): kalau ada file tapi tidak
        // valid, tolak seluruh pengajuan - supaya potong_kuota=0 di atas tidak
        // pernah tersimpan tanpa bukti yang benar-benar berhasil diunggah.
        $foto_izin_name = null;
        if ($ada_bukti_izin) {
            $ext = strtolower(pathinfo($_FILES['foto_bukti']['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
                outputJSON(['success' => false, 'message' => 'Format foto bukti tidak valid. Gunakan JPG atau PNG.']);
            }
            if ($_FILES['foto_bukti']['size'] > 6 * 1024 * 1024) {
                outputJSON(['success' => false, 'message' => 'Ukuran foto bukti maksimal 6MB.']);
            }
            $upload_dir = __DIR__ . '/assets/uploads/izin/';
            if (!file_exists($upload_dir)) mkdir($upload_dir, 0777, true);
            $foto_izin_name = $id_karyawan . '_izin_' . date('Ymd_His') . '_' . uniqid() . '.' . $ext;
            if (!move_uploaded_file($_FILES['foto_bukti']['tmp_name'], $upload_dir . $foto_izin_name)) {
                outputJSON(['success' => false, 'message' => 'Gagal mengunggah foto bukti. Silakan coba lagi.']);
            }
        }

        $stmt_izin_insert = $conn->prepare("INSERT INTO pengajuan_izin
            (id_karyawan, jenis, tanggal_mulai, tanggal_selesai, jumlah_hari, jumlah_hari_kerja,
             keperluan, lampiran, status, potong_kuota, id_cabang)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Pending', ?, ?)");
        $stmt_izin_insert->bind_param(
            "ssssiissii",
            $id_karyawan, $keterangan_param, $tanggal, $tanggal,
            $rincian['hari_kalender'], $rincian['hari_efektif'],
            $alasan_izin, $foto_izin_name, $potong_kuota, $id_cabang
        );

        if ($stmt_izin_insert->execute()) {
            $stmt_izin_insert->close();
            logActivity($conn, 'ajukan_izin', "Ajukan $keterangan_param dadakan via kiosk absen", $id_karyawan);
            pushAntreApprover($conn, (int)$id_cabang, "Pengajuan $keterangan_param baru",
                pushNamaKaryawan($conn, $id_karyawan) . ' · hari ini (via kiosk absen)',
                'kelola_pengajuan_izin.php', 'izin-kiosk-' . $id_karyawan . '-' . $tanggal);
            $ket_kuota = (!$potong_kuota && $keterangan_param === 'Sakit')
                ? ' Karena dilampiri bukti, permohonan ini tidak memotong kuota tahunan Anda.'
                : '';
            outputJSON([
                'success' => true,
                'title' => 'Permintaan Terkirim',
                'message' => "Permohonan $keterangan_param Anda telah dikirim dan menunggu persetujuan atasan.$ket_kuota"
            ]);
        } else {
            $stmt_izin_insert->close();
            outputJSON(['success' => false, 'message' => 'Gagal mengirim permohonan: ' . $conn->error]);
        }
    }
    // =======================================================================

    // OFF & Alpha tidak lagi bisa diajukan sendiri lewat kiosk - keduanya
    // butuh keputusan Admin (OFF lewat hari libur/entri manual, Alpha lewat
    // entri manual histori_absensi.php), bukan tombol self-service tanpa
    // alasan/persetujuan. Guard sisi server, bukan sekadar sembunyikan tombol.
    // Cuti khusus (Menikah dkk) juga harus lewat pengajuan_izin resmi
    // (staff_pengajuan_izin.php) supaya direview, bukan diinsert langsung
    // dari kiosk yang sessionless/tanpa autentikasi kuat.
    if (!$is_absen_pulang && !$is_dinas_luar && !$izin_dinas_hari_ini && in_array($keterangan_param, array_merge(['OFF', 'Alpha'], IZIN_JENIS_KHUSUS), true)) {
        $stmt_check->close();
        outputJSON(['success' => false, 'message' => 'Opsi ini sudah tidak tersedia untuk pengajuan mandiri. Gunakan menu Pengajuan Izin, atau hubungi Admin.']);
    }
    // =======================================================================

    if ($is_absen_pulang) {
        // ============== PROSES ABSEN PULANG ==============

        if (!$row_ada) {
            // Pulang dipilih sebagai AKSI PERTAMA hari ini - tidak ada baris
            // sama sekali, artinya karyawan lupa (atau sengaja belum) absen
            // masuk. Baris baru dibuat dengan jam_masuk KOSONG - sengaja
            // dibiarkan tampak sebagai anomali (bukan ditebak/ditutupi jadi
            // "Tepat Waktu"), supaya SPV/Admin bisa menanyakan langsung ke
            // karyawan saat meninjau data sebelum membuat slip gaji, alih-
            // alih sistem diam-diam mengarang jam masuk. Tidak ada
            // perhitungan lembur/pulang-cepat di sini karena tidak ada
            // jam_masuk sebagai pembanding shift - itu murni urusan admin
            // memperbaiki manual lewat histori_absensi.php kalau perlu.
            // Alasan wajib diisi di sini juga (bukan cuma dianjurkan) - ini titik
            // paling wajar untuk menagihnya karena karyawan sendiri yang baru
            // sadar lupa absen masuk, sebelum Admin/SPV sempat menanyakannya
            // lewat histori_absensi.php.
            // Verifikasi wajah (token + foto) sudah dikonsumsi di blok
            // $needs_face di atas - $face_verified/$face_confidence di sini
            // berasal dari situ (server), bukan dari input klien.
            $conn->begin_transaction();
            try {
                $stmt_final_check = $conn->prepare("SELECT id FROM absensi WHERE id_karyawan = ? AND tanggal = ? FOR UPDATE");
                $stmt_final_check->bind_param("ss", $id_karyawan, $tanggal);
                $stmt_final_check->execute();
                if ($stmt_final_check->get_result()->num_rows > 0) {
                    $conn->rollback();
                    $stmt_final_check->close();
                    $stmt_check->close();
                    outputJSON(['success' => false, 'message' => 'Absensi sudah tercatat.']);
                }
                $stmt_final_check->close();

                // status_masuk SENGAJA tidak diisi (NULL) - tabel ini defaultnya
                // 'Tepat Waktu' kalau kolomnya dilewati, yang justru menyesatkan
                // (seolah ada absen masuk yang tepat waktu). Ditulis eksplisit
                // NULL di sini supaya anomalinya benar-benar tampak kosong.
                // alasan/waktu_alasan dipakai di sini untuk "kenapa lupa absen
                // masuk" - baris jenis ini tidak pernah lewat alur alasan
                // check-in yang lain (Dinas Luar dkk.), jadi tidak bentrok makna.
                $waktu_alasan_tidak_masuk = date('Y-m-d H:i:s');
                $stmt_insert_pulang_saja = $conn->prepare(
                    "INSERT INTO absensi (id_karyawan, tanggal, jam_pulang, lokasi_pulang, keterangan, status_masuk, face_verified, face_confidence, input_method, alasan, waktu_alasan, is_onsite)
                     VALUES (?, ?, ?, ?, 'Hadir', NULL, 1, ?, 'qr_scan', ?, ?, ?)"
                );
                $is_onsite_flag = $is_onsite_karyawan ? 1 : 0;
                $stmt_insert_pulang_saja->bind_param("ssssdssi", $id_karyawan, $tanggal, $waktu, $lokasi, $face_confidence, $alasan_tidak_masuk, $waktu_alasan_tidak_masuk, $is_onsite_flag);

                if ($stmt_insert_pulang_saja->execute()) {
                    if ($capture_ready) saveAttendanceCapture($conn, $conn->insert_id, 'pulang', $capture_bytes);
                    logActivity($conn, 'absen_pulang_tanpa_masuk', "Absen pulang jam $waktu tanpa absen masuk sebelumnya - perlu ditinjau", $id_karyawan);
                    if (!$conn->commit()) throw new RuntimeException('Gagal menyimpan absensi pulang.');
                    $stmt_insert_pulang_saja->close();
                    $stmt_check->close();
                    outputJSON([
                        'success' => true,
                        'title' => 'Absen Pulang Tercatat',
                        'message' => "Absen pulang jam $waktu berhasil dicatat.<br><br>Karena tidak ada absen masuk hari ini, data ini akan ditandai untuk ditinjau Admin/Supervisor - Anda mungkin akan dihubungi untuk konfirmasi."
                    ]);
                } else {
                    $conn->rollback();
                    $stmt_insert_pulang_saja->close();
                    $stmt_check->close();
                    outputJSON(['success' => false, 'message' => 'Gagal merekam absensi pulang.']);
                }
            } catch (Exception $e) {
                $conn->rollback();
                $stmt_check->close();
                outputJSON(['success' => false, 'message' => 'Gagal merekam absensi pulang: ' . $e->getMessage()]);
            }
        }

        if ($is_hadir_masuk || $is_dinas_luar_status) {
            // Validasi Face untuk pulang (WAJIB jika masuknya Hadir atau Dinas Luar)
            if ($face_confidence === null || $face_confidence < $MIN_FACE_CONFIDENCE) {
                $stmt_check->close();
                outputJSON([
                    'success' => false,
                    'message' => '🔒 Verifikasi wajah wajib dilakukan untuk absen pulang. Confidence score minimal ' . $MIN_FACE_CONFIDENCE . '% diperlukan.',
                    'type' => 'face_required'
                ]);
            }
        }

        // ============== CEK PULANG CEPAT =================
        // Sudah ditangani di atas (blok PULANG CEPAT sebelum token wajah
        // dikonsumsi) - absen pulang lebih awal tidak lagi diblokir, hanya
        // ditandai untuk ditinjau lewat kolom izin_pulang_cepat di UPDATE bawah.
        // Overtime lewat jam pulang shift juga tidak diblokir: jam lemburnya
        // dihitung di slip gaji hanya untuk hari dengan izin lembur Disetujui
        // (lihat hitungJamLemburDisetujui() di lembur_functions.php).

        // $alasan_pulang sudah dibaca di atas (dibutuhkan lebih awal untuk
        // validasi dinas dadakan saat pulang).
        $foto_pulang_name = null;
        // ==============================================

        // $capture_bytes sudah dibaca+divalidasi di blok $needs_face di atas
        // kalau memang butuh wajah - jangan baca file upload yang sama dua kali.
        if ($capture_ready && $capture_bytes === null && ($is_hadir_masuk || $is_dinas_luar_status || isset($_FILES['foto_capture']))) {
            $capture_bytes = readAttendanceCapture($_FILES['foto_capture'] ?? null);
        }
        $conn->begin_transaction();
        // Update dengan data face jika ada
        // $face_verified and $face_confidence come only from the consumed server receipt.
        
        $dinas_pulang_dadakan_flag = $dinas_pulang_dadakan ? 1 : 0;
        // Status pulang cepat: pulang sebelum jam shift -> 'Pending' (antrean
        // tinjau, alasan baru menimpa yang lama bila diisi); pulang normal
        // dengan pengajuan yang masih Pending -> dikosongkan karena ternyata
        // tidak jadi pulang cepat. 'Disetujui' tidak pernah ditimpa (bisa saja
        // di-ACC atasan di sela request ini).
        $pulang_cepat_flag = $pulang_cepat_target !== null ? 1 : 0;
        $sql_pulang_cepat = ", izin_pulang_cepat = CASE
                WHEN izin_pulang_cepat = 'Disetujui' THEN izin_pulang_cepat
                WHEN ? = 1 THEN 'Pending'
                WHEN izin_pulang_cepat = 'Pending' THEN NULL
                ELSE izin_pulang_cepat END,
            alasan_pulang_cepat = COALESCE(?, alasan_pulang_cepat)";
        if ($face_verified) {
            $stmt_update = $conn->prepare("UPDATE absensi SET jam_pulang = ?, lokasi_pulang = ?, face_verified = 1, face_confidence = ?, alasan_pulang = ?, foto_pulang = ?, dinas_pulang_dadakan = ?$sql_pulang_cepat WHERE id = ? AND (jam_pulang IS NULL OR jam_pulang = '00:00:00')");
            $stmt_update->bind_param("ssdssiisi", $waktu, $lokasi, $face_confidence, $alasan_pulang, $foto_pulang_name, $dinas_pulang_dadakan_flag, $pulang_cepat_flag, $alasan_pulang_cepat_baru, $data_absen['id']);
        } else {
            $stmt_update = $conn->prepare("UPDATE absensi SET jam_pulang = ?, lokasi_pulang = ?, alasan_pulang = ?, foto_pulang = ?, dinas_pulang_dadakan = ?$sql_pulang_cepat WHERE id = ? AND (jam_pulang IS NULL OR jam_pulang = '00:00:00')");
            $stmt_update->bind_param("ssssiisi", $waktu, $lokasi, $alasan_pulang, $foto_pulang_name, $dinas_pulang_dadakan_flag, $pulang_cepat_flag, $alasan_pulang_cepat_baru, $data_absen['id']);
        }
        
        if ($stmt_update->execute() && $stmt_update->affected_rows > 0) {
            if ($capture_ready) saveAttendanceCapture($conn, $data_absen['id'], 'pulang', $capture_bytes);
            if ($dinas_pulang_dadakan) {
                $log_message = "Absen pulang jam $waktu di luar radius kantor (dinas luar dadakan): \"$alasan_pulang\" - perlu ditinjau" . ($face_verified ? " (Face Verified: {$face_confidence}%)" : "");
                logActivity($conn, 'absen_pulang_dinas_luar', $log_message, $id_karyawan);
            } else {
                $log_message = "Absen pulang jam $waktu" . ($face_verified ? " (Face Verified: {$face_confidence}%)" : "");
                logActivity($conn, 'absen_pulang', $log_message, $id_karyawan);
            }
            if ($pulang_cepat_target !== null) {
                logActivity($conn, 'absen_pulang_cepat',
                    "Absen pulang cepat jam $waktu (jam pulang shift $pulang_cepat_target) - perlu ditinjau", $id_karyawan);
            }

            if ($face_verified) {
                $stmt_face_log = $conn->prepare(
                    "INSERT INTO face_recognition_logs (id_karyawan, attempt_type, status, confidence_score, ip_address) 
                     VALUES (?, 'verification', 'success', ?, ?)"
                );
                $ip = $_SERVER['REMOTE_ADDR'];
                $stmt_face_log->bind_param("sds", $id_karyawan, $face_confidence, $ip);
                $stmt_face_log->execute();
                $stmt_face_log->close();
            }
            
            if (!$conn->commit()) throw new RuntimeException('Gagal menyimpan absensi pulang.');
            $stmt_update->close();
            $stmt_check->close();
            
            $pesan_pulang = "Absensi pulang berhasil direkam pada jam $waktu.";
            if ($dinas_pulang_dadakan) {
                $pesan_pulang .= "<br><br>Karena tercatat di luar radius kantor, absensi pulang ini ditandai sebagai dinas luar dan akan ditinjau Admin/Supervisor.";
            }
            if ($pulang_cepat_target !== null) {
                $pesan_pulang .= "<br><br>Karena sebelum jam pulang shift (" . date('H:i', strtotime($pulang_cepat_target)) . "), pulang cepat Anda akan ditinjau Admin/Supervisor.";
                $stmt_nama = $conn->prepare("SELECT nama_karyawan FROM karyawan WHERE id_karyawan = ?");
                $stmt_nama->bind_param("s", $id_karyawan);
                $stmt_nama->execute();
                $nama_push = $stmt_nama->get_result()->fetch_assoc()['nama_karyawan'] ?? $id_karyawan;
                $stmt_nama->close();
                // Batas bulanan pulang cepat hanya tanda untuk atasan (PULANG_CEPAT_MAKS_PER_BULAN).
                $pulang_cepat_ke = urutanPulangCepatBulan($conn, $id_karyawan, $tanggal);
                $tanda_batas = $pulang_cepat_ke > PULANG_CEPAT_MAKS_PER_BULAN
                    ? " · ke-{$pulang_cepat_ke} bulan ini ⚠ melebihi batas " . PULANG_CEPAT_MAKS_PER_BULAN . "x"
                    : "";
                pushAntreApprover($conn, (int)$id_cabang, 'Pulang cepat perlu ditinjau',
                    $nama_push . ' pulang ' . date('H:i', strtotime($waktu)) . ' (shift ' . date('H:i', strtotime($pulang_cepat_target)) . ')' . $tanda_batas,
                    'kelola_pengajuan_izin.php', 'pulang-cepat-' . $id_karyawan . '-' . $tanggal);
            }
            if ($face_verified) {
                $pesan_pulang .= " <br><small style='color: #28a745;'>🛡️ Wajah terverifikasi ({$face_confidence}%)</small>";
            }
            outputJSON([
                'success' => true,
                'message' => $pesan_pulang,
                'title' => $dinas_pulang_dadakan ? "Dinas Luar Tercatat" : ($pulang_cepat_target !== null ? "Pulang Cepat Tercatat" : "Selamat Beristirahat!")
            ]);
        } else {
            $conn->rollback();
            $stmt_update->close();
            $stmt_check->close();
            outputJSON(['success' => false, 'message' => 'Gagal merekam absensi pulang.']);
        }

    } else {
        // ============== PROSES ABSEN MASUK ==============
        // Dinas luar yang sudah disetujui di muka langsung final; dinas dadakan
        // tetap masuk antrean 'Pending Dinas' untuk di-ACC admin di hari-H.
        if ($izin_dinas_hari_ini) {
            $keterangan = 'Dinas Luar';
        } else {
            $keterangan = $is_dinas_luar ? 'Pending Dinas' : $keterangan_param;
        }
        $status_masuk = 'Tepat Waktu';
        $menit_terlambat = null;

        // Keterlambatan hanya berlaku pada HARI KERJA normal. Pada hari lembur
        // (mis. Sabtu) jam masuk memang tidak tetap - bisa 10:00 tergantung
        // penugasan - sehingga membandingkannya dengan jam_masuk_akhir shift
        // akan salah menandai 'Terlambat' dan memotong gaji lewat
        // rate_keterlambatan. Hari libur nasional diperlakukan sama.
        $hari_kerja_normal = isHariKerja($conn, $tanggal)
            && empty(getHariLibur($conn, $tanggal, $tanggal, $id_cabang));

        // Cek status keterlambatan HANYA untuk 'Hadir' (Pending Dinas kita anggap Tepat Waktu sementara, atau bisa juga terlambat jika mau)
        // Masuk Siang (setengah hari yang sudah disetujui) bebas dari Terlambat.
        $bebas_terlambat = $izin_setengah_hari_ini
            && $izin_setengah_hari_ini['sesi_setengah_hari'] === 'Masuk Siang';
        if ($keterangan == 'Hadir' && $hari_kerja_normal && !$bebas_terlambat) {
            $stmt_jam = $conn->prepare("SELECT jam_masuk_akhir FROM jam_kerja WHERE id_cabang = ?");
            $stmt_jam->bind_param("i", $id_cabang);
            $stmt_jam->execute();
            $rules = $stmt_jam->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt_jam->close();

            if (!empty($rules)) {
                $target_rule = null;
                if (count($rules) == 1) {
                    $target_rule = $rules[0];
                } else {
                    $min_diff = PHP_INT_MAX;
                    foreach ($rules as $rule) {
                        $diff = abs(strtotime($waktu) - strtotime($rule['jam_masuk_akhir']));
                        if ($diff < $min_diff) {
                            $min_diff = $diff;
                            $target_rule = $rule;
                        }
                    }
                }
                if ($target_rule) {
                    // Menit mentah lewat jam_masuk_akhir shift - fakta historis,
                    // independen dari tarif dispensasi/potongan (yang bisa
                    // berubah kapan saja lewat system_settings). Status
                    // 'Terlambat' baru berlaku setelah lewat masa dispensasi
                    // (default 10 menit), bukan begitu lewat jam_masuk_akhir
                    // persis - lihat keterlambatan_functions.php.
                    $selisih_menit = (int)round((strtotime($waktu) - strtotime($target_rule['jam_masuk_akhir'])) / 60);
                    if ($selisih_menit > 0) {
                        $menit_terlambat = $selisih_menit;
                        if (apakahTerlambat($menit_terlambat, getPengaturanKeterlambatan($conn, $id_cabang))) {
                            $status_masuk = 'Terlambat';
                        }
                    }
                }
            }
        }

        // Face verified status
        // $face_verified and $face_confidence come only from the consumed server receipt.

        // $capture_bytes sudah dibaca+divalidasi di blok $needs_face di atas
        // kalau memang butuh wajah - jangan baca file upload yang sama dua kali.
        if ($capture_ready && $capture_bytes === null && ($keterangan_param === 'Hadir' || isset($_FILES['foto_capture']))) {
            $capture_bytes = readAttendanceCapture($_FILES['foto_capture'] ?? null);
        }
        // Insert absensi masuk
        $conn->begin_transaction();
        try {
            $stmt_final_check = $conn->prepare("SELECT id FROM absensi WHERE id_karyawan = ? AND tanggal = ? FOR UPDATE");
            $stmt_final_check->bind_param("ss", $id_karyawan, $tanggal);
            $stmt_final_check->execute();
            
            if ($stmt_final_check->get_result()->num_rows > 0) {
                $conn->rollback();
                $stmt_final_check->close();
                $stmt_check->close();
                outputJSON(['success' => false, 'message' => 'Absensi sudah tercatat.']);
            }
            $stmt_final_check->close();

            // Handle Alasan dan Foto Bukti
            $alasan = isset($_POST['alasan']) ? sanitizeInput($_POST['alasan']) : null;
            
            $foto_bukti_name = null;
            if (isset($_FILES['foto_bukti']) && $_FILES['foto_bukti']['error'] == 0) {
                $upload_dir = __DIR__ . '/assets/uploads/absensi/';
                if (!file_exists($upload_dir)) mkdir($upload_dir, 0777, true);
                
                $ext = strtolower(pathinfo($_FILES['foto_bukti']['name'], PATHINFO_EXTENSION));
                $allowed_ext = ['jpg', 'jpeg', 'png'];
                if (in_array($ext, $allowed_ext) && $_FILES['foto_bukti']['size'] <= 6 * 1024 * 1024) {
                    $foto_bukti_name = $id_karyawan . '_' . date('Ymd_His') . '_' . uniqid() . '.' . $ext;
                    move_uploaded_file($_FILES['foto_bukti']['tmp_name'], $upload_dir . $foto_bukti_name);
                }
            }
            
            $waktu_alasan = ($alasan !== null) ? date('Y-m-d H:i:s') : null;
            $is_onsite_flag = $is_onsite_karyawan ? 1 : 0;

            // Insert data
            if ($face_verified) {
                $stmt_insert = $conn->prepare(
                    "INSERT INTO absensi (id_karyawan, tanggal, jam_masuk, lokasi_masuk, keterangan, status_masuk, menit_terlambat, face_verified, face_confidence, alasan, foto_bukti, waktu_alasan, is_onsite)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?)"
                );
                $stmt_insert->bind_param("ssssssidsssi", $id_karyawan, $tanggal, $waktu, $lokasi, $keterangan, $status_masuk, $menit_terlambat, $face_confidence, $alasan, $foto_bukti_name, $waktu_alasan, $is_onsite_flag);
            } else {
                $stmt_insert = $conn->prepare(
                    "INSERT INTO absensi (id_karyawan, tanggal, jam_masuk, lokasi_masuk, keterangan, status_masuk, menit_terlambat, alasan, foto_bukti, waktu_alasan, is_onsite)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt_insert->bind_param("ssssssisssi", $id_karyawan, $tanggal, $waktu, $lokasi, $keterangan, $status_masuk, $menit_terlambat, $alasan, $foto_bukti_name, $waktu_alasan, $is_onsite_flag);
            }
            
            if ($stmt_insert->execute()) {
                if ($capture_ready) saveAttendanceCapture($conn, $conn->insert_id, 'masuk', $capture_bytes);

                // Tandai baris absensi hari ini sebagai setengah hari (id absensi
                // diambil dari $stmt_insert, bukan $conn->insert_id yang bisa
                // tergeser oleh saveAttendanceCapture di atas).
                if ($izin_setengah_hari_ini && $keterangan === 'Hadir') {
                    $id_absen_baru = (int)$stmt_insert->insert_id;
                    $id_pengajuan_sh = (int)$izin_setengah_hari_ini['id'];
                    $stmt_sh = $conn->prepare("UPDATE absensi
                        SET dikonversi_izin_setengah_hari = 1, dikonversi_at = NOW(), id_pengajuan = ?
                        WHERE id = ?");
                    $stmt_sh->bind_param("ii", $id_pengajuan_sh, $id_absen_baru);
                    if (!$stmt_sh->execute()) {
                        throw new RuntimeException('Gagal menandai izin setengah hari.');
                    }
                    $stmt_sh->close();
                }

                $log_message = "Absen $keterangan ($status_masuk)" . ($face_verified ? " - Face Verified: {$face_confidence}%" : "");
                logActivity($conn, 'absen_masuk', $log_message, $id_karyawan);

                if ($face_verified) {
                    $stmt_face_log = $conn->prepare(
                        "INSERT INTO face_recognition_logs (id_karyawan, attempt_type, status, confidence_score, ip_address) 
                         VALUES (?, 'verification', 'success', ?, ?)"
                    );
                    $ip = $_SERVER['REMOTE_ADDR'];
                    $stmt_face_log->bind_param("sds", $id_karyawan, $face_confidence, $ip);
                    $stmt_face_log->execute();
                    $stmt_face_log->close();
                }

                if (!$conn->commit()) throw new RuntimeException('Gagal menyimpan absensi masuk.');
                $stmt_insert->close();
                $stmt_check->close();

                // Pesan sukses dinamis
                $pesan_sukses = "Absensi masuk Anda ($keterangan) berhasil direkam pada jam $waktu.";
                $judul_sukses = "Terima Kasih!";

                switch ($keterangan) {
                    // Sakit & Cuti tidak lagi muncul di sini - keduanya dibelokkan
                    // ke pengajuan_izin (Pending) lebih awal di atas.
                    case 'OFF':
                        $judul_sukses = "Selamat Libur!";
                        $pesan_sukses = "Absensi OFF telah dicatat. Selamat menikmati hari libur.";
                        break;
                    case 'Alpha':
                        $judul_sukses = "Konfirmasi Absen";
                        $pesan_sukses = "Status ALPHA telah dicatat. Silakan konfirmasi dengan atasan jika ada kendala.";
                        break;
                    case 'Pending Dinas':
                        pushAntreApprover($conn, (int)$id_cabang, 'Permintaan Dinas Luar menunggu ACC',
                            pushNamaKaryawan($conn, $id_karyawan) . " absen masuk $waktu",
                            'kelola_pengajuan_izin.php', 'dinas-' . $id_karyawan . '-' . $tanggal);
                        $judul_sukses = "Permintaan Dinas Terkirim";
                        $pesan_sukses = "Permohonan Dinas Luar Anda telah dikirim dan menunggu persetujuan Admin.";
                        if ($face_verified) {
                            $pesan_sukses .= "<br><small style='color: #28a745;'>🛡️ Wajah terverifikasi ({$face_confidence}%)</small>";
                        }
                        break;
                    case 'Hadir':
                        $judul_sukses = "Selamat Bekerja!";
                        $pesan_sukses = "Terima kasih, absensi masuk berhasil direkam pada jam $waktu.";
                        if ($face_verified) {
                            $pesan_sukses .= "<br><small style='color: #28a745;'>🛡️ Wajah terverifikasi ({$face_confidence}%)</small>";
                        }
                        break;
                }

                outputJSON([
                    'success' => true,
                    'message' => $pesan_sukses,
                    'title' => $judul_sukses,
                    'face_verified' => $face_verified
                ]);
            } else {
                $conn->rollback();
                $stmt_insert->close();
                $stmt_check->close();
                outputJSON(['success' => false, 'message' => 'Gagal merekam absensi masuk: ' . $conn->error]);
            }

        } catch (Exception $e) {
            $conn->rollback();
            $stmt_check->close();
            error_log("Error absensi: " . $e->getMessage());
            outputJSON(['success' => false, 'message' => 'Terjadi kesalahan sistem: ' . $e->getMessage()]);
        }
    }

    $stmt_check->close();

} catch (RuntimeException $e) {
    $conn->rollback();
    outputJSON(['success' => false, 'message' => $e->getMessage()]);
} catch (Exception $e) {
    $conn->rollback();
    error_log("Fatal error in proses_absen.php: " . $e->getMessage());
    outputJSON([
        'success' => false, 
        'message' => 'Terjadi kesalahan fatal pada server. Silakan coba lagi atau hubungi administrator.',
        'error_detail' => $e->getMessage()
    ]);
}
?>
