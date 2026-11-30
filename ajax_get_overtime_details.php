<?php
require 'config.php';
requireAdmin();

header('Content-Type: application/json');

if (!isset($_GET['id_karyawan']) || !isset($_GET['bulan']) || !isset($_GET['tahun'])) {
    echo json_encode(['success' => false, 'message' => 'Parameter tidak lengkap.']);
    exit;
}

$id_karyawan = sanitizeInput($_GET['id_karyawan']);
$bulan = intval($_GET['bulan']);
$tahun = intval($_GET['tahun']);

$sql = "SELECT a.tanggal
        FROM absensi a
        JOIN karyawan k ON a.id_karyawan = k.id_karyawan
        WHERE k.id_karyawan = ? 
        AND MONTH(a.tanggal) = ? 
        AND YEAR(a.tanggal) = ?
        AND a.keterangan IN ('Hadir', 'Dinas Luar')
        -- Sama persis dengan hitungan total_overtime: hanya tanggal ber-izin lembur
        -- Disetujui yang pulangnya lewat jam pulang shift / 18:00 (lembur_functions.php)
        AND " . sqlKondisiOvertime() . "
        ORDER BY a.tanggal DESC";

$stmt = $conn->prepare($sql);
$stmt->bind_param("sii", $id_karyawan, $bulan, $tahun);
$stmt->execute();
$result = $stmt->get_result();

$data = [];
$hari_indo = [
    'Sunday' => 'Minggu',
    'Monday' => 'Senin',
    'Tuesday' => 'Selasa',
    'Wednesday' => 'Rabu',
    'Thursday' => 'Kamis',
    'Friday' => 'Jumat',
    'Saturday' => 'Sabtu'
];

while ($row = $result->fetch_assoc()) {
    $timestamp = strtotime($row['tanggal']);
    $hari_eng = date('l', $timestamp);
    $hari = $hari_indo[$hari_eng];
    $tanggal_indo = date('d-m-Y', $timestamp);
    
    $data[] = [
        'hari' => $hari,
        'tanggal' => $tanggal_indo
    ];
}

$stmt->close();

echo json_encode([
    'success' => true,
    'data' => $data
]);
?>

