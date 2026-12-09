# ESP32 QR Door Access Control & Backend Sync

Sistem kontrol akses pintu berbasis **ESP32 DevKit V1**, scanner QR **GROW GM861** (mode Serial/UART TTL), **modul relay 1 channel 5V optocoupler**, **kunci pintu DC *Fail-Safe* 12V**, serta **backend PHP mandiri** (`sync_akses.php` dan `ManajemenPintu.php`) dengan dukungan *offline-first* (`LittleFS`), kontrol status pintu aktif/nonaktif, dan *anti-passback*.

---

## Fitur Utama

* **Verifikasi Lokal (`LittleFS`):** Menyimpan cache daftar karyawan aktif (`/karyawan.csv`), status pintu (`/pintu_status.txt`), dan antrean log tertunda (`/log_pending.csv`) agar pintu tetap dapat beroperasi saat jaringan terputus.
* **Sinkronisasi Berkala & Instan:** Mengirim log scan secara langsung saat terhubung ke server dan memperbarui `karyawan_aktif` serta `pintu_nonaktif` setiap 15 menit.
* **Kontrol Status Pintu:** Menolak akses (`DENIED`) dan mencegah pembukaan kunci ketika pintu dinonaktifkan dari panel manajemen.
* **Anti-Passback di Server:** Mencegah pencatatan dan akses ganda berulang dalam jeda 30 detik berdasarkan waktu scan (`scanned_at`) untuk kombinasi karyawan dan pintu yang sama.
* **Panel Manajemen & Log Akses:** Mengelola daftar pintu, mengubah status aktif/nonaktif, serta menyaring riwayat akses dengan format tanggal Indonesia (`Hari, dd-mm-yyyy` WIB).

---

## Perangkat Keras & Pinout

| Komponen | Pin / Koneksi | Keterangan |
| :--- | :--- | :--- |
| **ESP32 DevKit V1** | Mikrokontroler utama | Menjalankan `firmware/akses.ino` |
| **GROW GM861** | `TXD` -> `GPIO 18` (`RXD2`)<br>`RXD` -> `GPIO 19` (`TXD2`) | UART `9600 bps`, `8-N-1`, suplai `3.3V` + kapasitor penyaring |
| **Relay 1 Ch 5V Optocoupler** | `IN` -> `GPIO 23`<br>`VCC` -> Adaptor `5V (+)`<br>`GND` -> `GND` bersama | Mode *High Level Trigger*; terminal `COM` & `NC` untuk kunci *Fail-Safe* |
| **Buzzer** | `+` -> `GPIO 25`, `-` -> `GND` | Indikator suara scan masuk, diterima, dan ditolak |
| **Kunci Pintu 12V DC** | Adaptor `12V` terpisah + dioda `1N4007` | Dioda paralel terbalik (katoda/gelang putih ke `+` kunci) |

> **Catatan Catu Daya:** Pisahkan adaptor `5V` untuk logika/relay dari adaptor `12V` untuk kunci pintu, serta satukan jalur `GND` agar referensi sinyal dan proteksi lonjakan induksi tetap aman.

---

## Mengubah GROW GM861 ke Mode Serial (UART TTL)

1. Hubungkan `VCC` (`3.3V`), `GND`, `TXD` (`GPIO 18`), dan `RXD` (`GPIO 19`) tanpa menghubungkan jalur data USB (`D+`/`D-`).
2. Pindai kode QR pengaturan (*setup barcode*) pada buku manual GROW GM861 untuk masuk ke mode konfigurasi dan memilih **Serial Output / UART**.
3. Pindai kode pengaturan *baud rate* **`9600`** agar sesuai dengan `Serial2.begin(9600, SERIAL_8N1, RXD2, TXD2)`.
4. Uji pemindaian QR dan pastikan payload tampil bersih pada *Serial Monitor* (`115200 bps`).

---

## Struktur Repositori

```text
├── firmware/
│   └── akses.ino          # Firmware ESP32 (scan QR, LittleFS cache & pending log, sync)
├── sync_akses.php         # Endpoint JSON autentikasi X-API-KEY, anti-passback & sync data
├── ManajemenPintu.php     # Halaman manajemen pintu, status aktif/nonaktif & filter log akses
└── README.md              # Dokumentasi proyek
