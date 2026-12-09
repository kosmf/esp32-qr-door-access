<?php
// File: api_mobile/sync_akses.php

header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/db.php';
date_default_timezone_set('Asia/Jakarta');

$apiKey = $_SERVER['HTTP_X_API_KEY'] ?? '';
$validApiKey = 'XXXXXXXXX';

if ($apiKey !== $validApiKey) {
    http_response_code(401);
    echo json_encode(['status' => 'DENIED', 'message' => 'Unauthorized']);
    exit;
}

// Jeda anti-passback per kode_karyawan dan kode_pintu (detik)
$antiPassbackSeconds = 30;

$rawBody = file_get_contents('php://input');
$data = json_decode($rawBody, true);
$logs = (is_array($data) && isset($data['logs']) && is_array($data['logs'])) ? $data['logs'] : [];

// Urutkan log berdasarkan waktu scan jika dikirim dalam batch (misalnya log pending)
usort($logs, static function ($a, $b) {
    $ta = isset($a['waktu']) ? strtotime((string)$a['waktu']) : 0;
    $tb = isset($b['waktu']) ? strtotime((string)$b['waktu']) : 0;
    return $ta <=> $tb;
});

try {
    $pdo->beginTransaction();

    // Ambil status aktif pintu (bukan hanya yang aktif = 1) agar bisa bedakan nonaktif vs tidak terdaftar
    $stmtPintu = $pdo->prepare("SELECT id, aktif FROM pintu WHERE kode_pintu = :kode_pintu LIMIT 1");
    $stmtLastGrant = $pdo->prepare("
        SELECT scanned_at, TIMESTAMPDIFF(SECOND, scanned_at, :scanned_at) AS selisih_detik
        FROM access_log
        WHERE kode_pintu = :kode_pintu
          AND kode_karyawan = :kode_karyawan
          AND status_akses = 'GRANTED'
          AND scanned_at <= :scanned_at_ref
        ORDER BY scanned_at DESC, id DESC
        LIMIT 1
    ");
    $stmtInsertLog = $pdo->prepare("
        INSERT INTO access_log (
            pintu_id, kode_pintu, kode_karyawan, nama_karyawan,
            status_akses, keterangan, ip_address, scanned_at
        ) VALUES (
            :pintu_id, :kode_pintu, :kode_karyawan, :nama_karyawan,
            :status_akses, :keterangan, :ip_address, :scanned_at
        )
    ");

    $inserted = 0;
    $ipAddress = $_SERVER['REMOTE_ADDR'] ?? null;

    foreach ($logs as $item) {
        $kodePintu = isset($item['pintu']) && trim((string)$item['pintu']) !== ''
            ? strtoupper(trim((string)$item['pintu']))
            : 'PINTU_01';
        $kodeKaryawan = isset($item['kode']) ? trim((string)$item['kode']) : '';
        $namaKaryawan = isset($item['nama']) && trim((string)$item['nama']) !== '' ? trim((string)$item['nama']) : null;
        $statusAkses = (isset($item['status']) && strtoupper((string)$item['status']) === 'GRANTED') ? 'GRANTED' : 'DENIED';
        $keterangan = isset($item['keterangan']) && trim((string)$item['keterangan']) !== ''
            ? trim((string)$item['keterangan'])
            : 'Sync lokal ESP32';
        $scannedAt = (isset($item['waktu']) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string)$item['waktu']))
            ? (string)$item['waktu']
            : date('Y-m-d H:i:s');

        if ($kodeKaryawan === '') {
            continue;
        }

        $pintuId = null;
        $pintuAktif = false;

        $stmtPintu->execute([':kode_pintu' => $kodePintu]);
        $rowPintu = $stmtPintu->fetch(PDO::FETCH_ASSOC);
        if ($rowPintu) {
            $pintuId = (int)$rowPintu['id'];
            $pintuAktif = ((int)($rowPintu['aktif'] ?? 0) === 1);
        }

        // Jika pintu tidak aktif / tidak terdaftar, paksa DENIED
        if (!$pintuAktif) {
            $statusAkses = 'DENIED';
            $keterangan = $rowPintu
                ? "Pintu {$kodePintu} sedang nonaktif"
                : "Pintu {$kodePintu} tidak terdaftar";
        }

        // Cek anti-passback hanya jika pintu aktif dan status awal scan adalah GRANTED
        if ($pintuAktif && $statusAkses === 'GRANTED' && $antiPassbackSeconds > 0) {
            $stmtLastGrant->execute([
                ':kode_pintu'     => $kodePintu,
                ':kode_karyawan'  => $kodeKaryawan,
                ':scanned_at'     => $scannedAt,
                ':scanned_at_ref' => $scannedAt,
            ]);
            $lastGrant = $stmtLastGrant->fetch(PDO::FETCH_ASSOC);

            if ($lastGrant) {
                $selisihDetik = (int)($lastGrant['selisih_detik'] ?? $antiPassbackSeconds);
                if ($selisihDetik >= 0 && $selisihDetik < $antiPassbackSeconds) {
                    $sisaDetik = $antiPassbackSeconds - $selisihDetik;
                    $statusAkses = 'DENIED';
                    $keterangan = "Anti-passback aktif di {$kodePintu} (scan ulang dalam {$selisihDetik}d, sisa {$sisaDetik}d)";
                }
            }
        }

        $stmtInsertLog->execute([
            ':pintu_id'      => $pintuId,
            ':kode_pintu'    => $kodePintu,
            ':kode_karyawan' => $kodeKaryawan,
            ':nama_karyawan' => $namaKaryawan,
            ':status_akses'  => $statusAkses,
            ':keterangan'    => $keterangan,
            ':ip_address'    => $ipAddress,
            ':scanned_at'    => $scannedAt,
        ]);
        $inserted++;
    }

    $stmtEmp = $pdo->query("
        SELECT kode, nama
        FROM employee
        WHERE aktif = 1
          AND (resign IS NULL OR resign = '0000-00-00')
        ORDER BY kode ASC
    ");
    $karyawanAktif = $stmtEmp->fetchAll(PDO::FETCH_ASSOC);

    $stmtPintuOff = $pdo->query("
        SELECT kode_pintu
        FROM pintu
        WHERE aktif = 0
        ORDER BY kode_pintu ASC
    ");
    $pintuNonaktif = $stmtPintuOff->fetchAll(PDO::FETCH_COLUMN);

    $pdo->commit();

    echo json_encode([
        'status'         => 'OK',
        'log_diterima'   => $inserted,
        'server_time'    => date('Y-m-d H:i:s'),
        'karyawan_aktif' => $karyawanAktif,
        'pintu_nonaktif' => $pintuNonaktif
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    error_log('[sync_akses.php] Error: ' . $e->getMessage());
    echo json_encode(['status' => 'ERROR', 'message' => 'Gagal sinkronisasi']);
}
