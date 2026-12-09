<?php
// File: ManajemenPintu.php (Standalone PHP)

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set('Asia/Jakarta');

if (file_exists(__DIR__ . '/db.php')) {
    require_once __DIR__ . '/db.php';
}

function h(?string $val): string
{
    return htmlspecialchars((string)$val, ENT_QUOTES, 'UTF-8');
}

function formatHariTanggalId(?string $dateTimeStr): string
{
    if (!$dateTimeStr) {
        return '-';
    }
    $ts = strtotime($dateTimeStr);
    if ($ts === false) {
        return htmlspecialchars($dateTimeStr, ENT_QUOTES, 'UTF-8');
    }

    $hariMap = [
        'Sunday'    => 'Minggu',
        'Monday'    => 'Senin',
        'Tuesday'   => 'Selasa',
        'Wednesday' => 'Rabu',
        'Thursday'  => 'Kamis',
        'Friday'    => 'Jumat',
        'Saturday'  => 'Sabtu',
    ];

    $hariEn = date('l', $ts);
    $hariId = $hariMap[$hariEn] ?? $hariEn;

    return $hariId . ', ' . date('d-m-Y', $ts);
}

function formatHariTanggalJamId(?string $dateTimeStr): string
{
    if (!$dateTimeStr) {
        return '-';
    }
    $ts = strtotime($dateTimeStr);
    if ($ts === false) {
        return htmlspecialchars($dateTimeStr, ENT_QUOTES, 'UTF-8');
    }

    return formatHariTanggalId($dateTimeStr) . ' ' . date('H:i:s', $ts) . ' WIB';
}

$dbPdo = (isset($pdo) && $pdo instanceof PDO) ? $pdo : null;
$dbMysqli = null;
if (!$dbPdo) {
    if (isset($db) && $db instanceof mysqli) {
        $dbMysqli = $db;
    } elseif (isset($conn) && $conn instanceof mysqli) {
        $dbMysqli = $conn;
    }
}

if (empty($_SESSION['csrf_token_pintu'])) {
    $_SESSION['csrf_token_pintu'] = bin2hex(random_bytes(32));
}
$csrfToken = (string)$_SESSION['csrf_token_pintu'];

$flashSuccess = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string)($_POST['csrf_token'] ?? '');

    if ($postedToken === '' || !hash_equals($csrfToken, $postedToken)) {
        $flashError = 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.';
    } else {
        $action = trim((string)($_POST['action'] ?? ''));

        if ($action === 'tambah_pintu') {
            $kodePintu = strtoupper(trim((string)($_POST['kode_pintu'] ?? '')));
            $namaPintu = trim((string)($_POST['nama_pintu'] ?? ''));
            $lokasiPintu = trim((string)($_POST['lokasi'] ?? ''));
            $aktif = isset($_POST['aktif']) ? 1 : 0;

            if ($kodePintu === '' || $namaPintu === '') {
                $flashError = 'Kode pintu dan nama pintu wajib diisi.';
            } elseif (!preg_match('/^[A-Z0-9_-]{2,32}$/', $kodePintu)) {
                $flashError = 'Kode pintu hanya boleh berisi huruf kapital, angka, underscore (_), atau strip (-), panjang 2-32 karakter.';
            } else {
                try {
                    if ($dbPdo) {
                        $stmtCek = $dbPdo->prepare("SELECT id FROM pintu WHERE kode_pintu = :kode LIMIT 1");
                        $stmtCek->execute([':kode' => $kodePintu]);
                        if ($stmtCek->fetch()) {
                            $flashError = "Kode pintu '{$kodePintu}' sudah terdaftar.";
                        } else {
                            $stmtIns = $dbPdo->prepare("
                                INSERT INTO pintu (kode_pintu, nama_pintu, lokasi, aktif, created_at)
                                VALUES (:kode_pintu, :nama_pintu, :lokasi, :aktif, NOW())
                            ");
                            $stmtIns->execute([
                                ':kode_pintu' => $kodePintu,
                                ':nama_pintu' => $namaPintu,
                                ':lokasi'     => $lokasiPintu !== '' ? $lokasiPintu : null,
                                ':aktif'      => $aktif,
                            ]);
                            $flashSuccess = "Pintu baru '{$kodePintu} - {$namaPintu}' berhasil ditambahkan.";
                        }
                    } elseif ($dbMysqli) {
                        $stmtCek = $dbMysqli->prepare("SELECT id FROM pintu WHERE kode_pintu = ? LIMIT 1");
                        $stmtCek->bind_param('s', $kodePintu);
                        $stmtCek->execute();
                        $stmtCek->store_result();
                        if ($stmtCek->num_rows > 0) {
                            $flashError = "Kode pintu '{$kodePintu}' sudah terdaftar.";
                        } else {
                            $lokasiParam = $lokasiPintu !== '' ? $lokasiPintu : null;
                            $stmtIns = $dbMysqli->prepare("
                                INSERT INTO pintu (kode_pintu, nama_pintu, lokasi, aktif, created_at)
                                VALUES (?, ?, ?, ?, NOW())
                            ");
                            $stmtIns->bind_param('sssi', $kodePintu, $namaPintu, $lokasiParam, $aktif);
                            $stmtIns->execute();
                            $flashSuccess = "Pintu baru '{$kodePintu} - {$namaPintu}' berhasil ditambahkan.";
                        }
                        $stmtCek->close();
                    } else {
                        $flashError = 'Koneksi database tidak ditemukan. Periksa file db.php.';
                    }
                } catch (Throwable $e) {
                    error_log('[ManajemenPintu::tambah_pintu] ' . $e->getMessage());
                    $flashError = 'Gagal menyimpan data pintu.';
                }
            }
        } elseif ($action === 'toggle_pintu') {
            $pintuId = (int)($_POST['pintu_id'] ?? 0);
            $statusBaru = ((int)($_POST['status_baru'] ?? 0) === 1) ? 1 : 0;

            if ($pintuId > 0) {
                try {
                    if ($dbPdo) {
                        $stmtUpd = $dbPdo->prepare("UPDATE pintu SET aktif = :aktif WHERE id = :id");
                        $stmtUpd->execute([':aktif' => $statusBaru, ':id' => $pintuId]);
                        $flashSuccess = 'Status pintu berhasil diperbarui.';
                    } elseif ($dbMysqli) {
                        $stmtUpd = $dbMysqli->prepare("UPDATE pintu SET aktif = ? WHERE id = ?");
                        $stmtUpd->bind_param('ii', $statusBaru, $pintuId);
                        $stmtUpd->execute();
                        $flashSuccess = 'Status pintu berhasil diperbarui.';
                    } else {
                        $flashError = 'Koneksi database tidak ditemukan. Periksa file db.php.';
                    }
                } catch (Throwable $e) {
                    error_log('[ManajemenPintu::toggle_pintu] ' . $e->getMessage());
                    $flashError = 'Gagal mengubah status pintu.';
                }
            }
        }
    }
}

$filterPintu = strtoupper(trim((string)($_GET['kode_pintu'] ?? '')));
$filterStatus = strtoupper(trim((string)($_GET['status_akses'] ?? '')));
$filterCari = trim((string)($_GET['cari'] ?? ''));
$filterTanggal = trim((string)($_GET['tanggal'] ?? ''));
if ($filterTanggal !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $filterTanggal)) {
    $filterTanggal = '';
}

$daftarPintu = [];
$logAkses = [];

try {
    if ($dbPdo) {
        $stmtPintu = $dbPdo->query("SELECT id, kode_pintu, nama_pintu, lokasi, aktif, created_at FROM pintu ORDER BY kode_pintu ASC");
        $daftarPintu = $stmtPintu->fetchAll(PDO::FETCH_ASSOC);

        $where = [];
        $params = [];

        if ($filterPintu !== '') {
            $where[] = "kode_pintu = :kode_pintu";
            $params[':kode_pintu'] = $filterPintu;
        }
        if ($filterStatus === 'GRANTED' || $filterStatus === 'DENIED') {
            $where[] = "status_akses = :status_akses";
            $params[':status_akses'] = $filterStatus;
        }
        if ($filterTanggal !== '') {
            $where[] = "DATE(scanned_at) = :tanggal";
            $params[':tanggal'] = $filterTanggal;
        }
        if ($filterCari !== '') {
            $where[] = "(kode_karyawan LIKE :cari OR nama_karyawan LIKE :cari2 OR keterangan LIKE :cari3)";
            $like = '%' . $filterCari . '%';
            $params[':cari'] = $like;
            $params[':cari2'] = $like;
            $params[':cari3'] = $like;
        }

        $sqlLog = "
            SELECT id, pintu_id, kode_pintu, kode_karyawan, nama_karyawan,
                   status_akses, keterangan, scanned_at
            FROM access_log
        ";
        if (!empty($where)) {
            $sqlLog .= " WHERE " . implode(" AND ", $where);
        }
        $sqlLog .= " ORDER BY scanned_at DESC, id DESC LIMIT 200";

        $stmtLog = $dbPdo->prepare($sqlLog);
        $stmtLog->execute($params);
        $logAkses = $stmtLog->fetchAll(PDO::FETCH_ASSOC);
    } elseif ($dbMysqli) {
        $resPintu = $dbMysqli->query("SELECT id, kode_pintu, nama_pintu, lokasi, aktif, created_at FROM pintu ORDER BY kode_pintu ASC");
        if ($resPintu) {
            while ($r = $resPintu->fetch_assoc()) {
                $daftarPintu[] = $r;
            }
        }

        $where = [];
        $types = '';
        $bindVals = [];

        if ($filterPintu !== '') {
            $where[] = "kode_pintu = ?";
            $types .= 's';
            $bindVals[] = $filterPintu;
        }
        if ($filterStatus === 'GRANTED' || $filterStatus === 'DENIED') {
            $where[] = "status_akses = ?";
            $types .= 's';
            $bindVals[] = $filterStatus;
        }
        if ($filterTanggal !== '') {
            $where[] = "DATE(scanned_at) = ?";
            $types .= 's';
            $bindVals[] = $filterTanggal;
        }
        if ($filterCari !== '') {
            $where[] = "(kode_karyawan LIKE ? OR nama_karyawan LIKE ? OR keterangan LIKE ?)";
            $like = '%' . $filterCari . '%';
            $types .= 'sss';
            $bindVals[] = $like;
            $bindVals[] = $like;
            $bindVals[] = $like;
        }

        $sqlLog = "
            SELECT id, pintu_id, kode_pintu, kode_karyawan, nama_karyawan,
                   status_akses, keterangan, scanned_at
            FROM access_log
        ";
        if (!empty($where)) {
            $sqlLog .= " WHERE " . implode(" AND ", $where);
        }
        $sqlLog .= " ORDER BY scanned_at DESC, id DESC LIMIT 200";

        $stmtLog = $dbMysqli->prepare($sqlLog);
        if ($types !== '') {
            $stmtLog->bind_param($types, ...$bindVals);
        }
        $stmtLog->execute();
        $resLog = $stmtLog->get_result();
        while ($r = $resLog->fetch_assoc()) {
            $logAkses[] = $r;
        }
    } else {
        if ($flashError === '') {
            $flashError = 'Koneksi database tidak ditemukan. Periksa file db.php.';
        }
    }
} catch (Throwable $e) {
    error_log('[ManajemenPintu::load] ' . $e->getMessage());
    if ($flashError === '') {
        $flashError = 'Gagal memuat data pintu atau log akses.';
    }
}

$selfUrl = h($_SERVER['PHP_SELF'] ?? 'ManajemenPintu.php');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manajemen Pintu &amp; Log Akses</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container-fluid py-3">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h4 class="mb-0">Manajemen Pintu &amp; Log Akses</h4>
        <span class="text-muted small">Waktu Server: <?= h(formatHariTanggalJamId(date('Y-m-d H:i:s'))) ?></span>
    </div>

    <?php if ($flashSuccess !== ''): ?>
        <div class="alert alert-success" role="alert"><?= h($flashSuccess) ?></div>
    <?php endif; ?>

    <?php if ($flashError !== ''): ?>
        <div class="alert alert-danger" role="alert"><?= h($flashError) ?></div>
    <?php endif; ?>

    <div class="row">
        <div class="col-md-4 mb-4">
            <div class="card shadow-sm">
                <div class="card-header">
                    <strong>Tambah Pintu Baru</strong>
                </div>
                <div class="card-body">
                    <form method="post" action="<?= $selfUrl ?>">
                        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                        <input type="hidden" name="action" value="tambah_pintu">

                        <div class="mb-3">
                            <label for="kode_pintu" class="form-label">Kode Pintu *</label>
                            <input
                                type="text"
                                class="form-control"
                                id="kode_pintu"
                                name="kode_pintu"
                                placeholder="PINTU_02"
                                required
                            >
                            <div class="form-text">Harus sama dengan kodePintu pada skrip ESP32.</div>
                        </div>

                        <div class="mb-3">
                            <label for="nama_pintu" class="form-label">Nama Pintu *</label>
                            <input
                                type="text"
                                class="form-control"
                                id="nama_pintu"
                                name="nama_pintu"
                                placeholder="Pintu Ruang Server / Gudang"
                                required
                            >
                        </div>

                        <div class="mb-3">
                            <label for="lokasi" class="form-label">Lokasi</label>
                            <input
                                type="text"
                                class="form-control"
                                id="lokasi"
                                name="lokasi"
                                placeholder="Lantai 1 - Lobby Utama"
                            >
                        </div>

                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" id="aktif" name="aktif" value="1" checked>
                            <label class="form-check-label" for="aktif">
                                Pintu Aktif
                            </label>
                        </div>

                        <button type="submit" class="btn btn-primary w-100">Simpan Pintu</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-md-8 mb-4">
            <div class="card shadow-sm">
                <div class="card-header">
                    <strong>Daftar Pintu Terdaftar (<?= count($daftarPintu) ?>)</strong>
                </div>
                <div class="card-body table-responsive">
                    <table class="table table-bordered table-striped table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Kode Pintu</th>
                                <th>Nama Pintu</th>
                                <th>Lokasi</th>
                                <th>Status</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($daftarPintu)): ?>
                                <tr>
                                    <td colspan="5" class="text-center text-muted">Belum ada data pintu.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($daftarPintu as $p): ?>
                                    <?php $isAktif = ((int)($p['aktif'] ?? 0) === 1); ?>
                                    <tr>
                                        <td><code><?= h($p['kode_pintu'] ?? '') ?></code></td>
                                        <td><?= h($p['nama_pintu'] ?? '') ?></td>
                                        <td><?= h($p['lokasi'] ?? '-') ?></td>
                                        <td>
                                            <?php if ($isAktif): ?>
                                                <span class="badge bg-success">AKTIF</span>
                                            <?php else: ?>
                                                <span class="badge bg-secondary">NONAKTIF</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <form method="post" action="<?= $selfUrl ?>" class="d-inline">
                                                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                                <input type="hidden" name="action" value="toggle_pintu">
                                                <input type="hidden" name="pintu_id" value="<?= (int)($p['id'] ?? 0) ?>">
                                                <input type="hidden" name="status_baru" value="<?= $isAktif ? 0 : 1 ?>">
                                                <button type="submit" class="btn btn-sm <?= $isAktif ? 'btn-outline-warning' : 'btn-outline-success' ?>">
                                                    <?= h($isAktif ? 'Nonaktifkan' : 'Aktifkan') ?>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="card shadow-sm">
        <div class="card-header">
            <strong>Log Akses Pintu (200 Data Terbaru)</strong>
        </div>
        <div class="card-body">
            <form method="get" action="<?= $selfUrl ?>" class="row g-2 mb-3">
                <div class="col-md-3">
                    <select name="kode_pintu" class="form-select form-select-sm">
                        <option value="">-- Semua Pintu --</option>
                        <?php foreach ($daftarPintu as $p): ?>
                            <?php $kp = (string)($p['kode_pintu'] ?? ''); ?>
                            <option value="<?= h($kp) ?>" <?= ($filterPintu === strtoupper($kp)) ? 'selected' : '' ?>>
                                <?= h($kp) ?> - <?= h($p['nama_pintu'] ?? '') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-2">
                    <select name="status_akses" class="form-select form-select-sm">
                        <option value="">-- Semua Status --</option>
                        <option value="GRANTED" <?= ($filterStatus === 'GRANTED') ? 'selected' : '' ?>>GRANTED</option>
                        <option value="DENIED" <?= ($filterStatus === 'DENIED') ? 'selected' : '' ?>>DENIED</option>
                    </select>
                </div>

                <div class="col-md-2">
                    <input
                        type="date"
                        name="tanggal"
                        class="form-control form-control-sm"
                        value="<?= h($filterTanggal) ?>"
                    >
                </div>

                <div class="col-md-3">
                    <input
                        type="text"
                        name="cari"
                        class="form-control form-control-sm"
                        placeholder="Cari kode/nama karyawan atau ket..."
                        value="<?= h($filterCari) ?>"
                    >
                </div>

                <div class="col-md-2 d-flex gap-1">
                    <button type="submit" class="btn btn-sm btn-dark w-100">Filter</button>
                    <a href="<?= $selfUrl ?>" class="btn btn-sm btn-outline-secondary">Reset</a>
                </div>
            </form>

            <div class="table-responsive">
                <table class="table table-bordered table-hover table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Waktu Scan</th>
                            <th>Pintu</th>
                            <th>Kode</th>
                            <th>Nama Karyawan</th>
                            <th>Status</th>
                            <th>Keterangan</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($logAkses)): ?>
                            <tr>
                                <td colspan="6" class="text-center text-muted">Tidak ada data log akses.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($logAkses as $row): ?>
                                <?php $st = strtoupper((string)($row['status_akses'] ?? 'DENIED')); ?>
                                <tr>
                                    <td><?= h(formatHariTanggalJamId($row['scanned_at'] ?? '')) ?></td>
                                    <td><code><?= h($row['kode_pintu'] ?? '') ?></code></td>
                                    <td><code><?= h($row['kode_karyawan'] ?? '') ?></code></td>
                                    <td><?= h($row['nama_karyawan'] ?? '-') ?></td>
                                    <td>
                                        <?php if ($st === 'GRANTED'): ?>
                                            <span class="badge bg-success">GRANTED</span>
                                        <?php else: ?>
                                            <span class="badge bg-danger">DENIED</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= h($row['keterangan'] ?? '-') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
</body>
</html>
