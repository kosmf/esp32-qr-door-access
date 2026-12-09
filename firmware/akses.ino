#include <WiFi.h>
#include <HTTPClient.h>
#include <WiFiClientSecure.h>
#include <LittleFS.h>
#include <time.h>

// Konfigurasi WiFi
const char* ssid     = "XXXXXXXXXX";
const char* password = ""; // Isi password WiFi 

// Endpoint Sinkronisasi WebERP & Identitas Pintu
const char* syncUrl   = "https:/your-domain/sync_akses.php";
const char* apiKey    = "XXXXXXXXXXXXX";
const char* kodePintu = "PINTU_01";

// Interval download data karyawan aktif saja: setiap 15 menit
const unsigned long DOWNLOAD_EMP_INTERVAL_MS = 15UL * 60UL * 1000UL;

// Jeda pengaman agar tidak memicu respons ganda setelah 1x scan
const unsigned long JEDA_SETELAH_SCAN_MS = 1500;
const unsigned long scanCooldownMs       = 5000;

// Pin Hardware
#define RXD2       18 // Dari TXD modul GROW GM861
#define TXD2       19 // Ke RXD modul GROW GM861
#define RELAY_PIN  23 // Pin kontrol relay kunci pintu
#define BUZZER_PIN 25 // (+) buzzer PC ke GPIO 25, (-) ke GND

// true = passive buzzer (pakai tone), false = active buzzer (pakai HIGH/LOW)
const bool USE_TONE_BUZZER = true;

const char* FILE_KARYAWAN    = "/karyawan.csv";
const char* FILE_LOG_TEMP    = "/log_pending.csv";
const char* FILE_PINTU_STAT  = "/pintu_status.txt";

String lastKode = "";
unsigned long lastScanTime = 0;
unsigned long lastEmpDownloadMs = 0;
bool pintuAktifLokal = true;

void simpanStatusPintuLokal(bool aktif) {
  pintuAktifLokal = aktif;
  File f = LittleFS.open(FILE_PINTU_STAT, "w");
  if (f) {
    f.println(aktif ? "1" : "0");
    f.close();
  }
}

void muatStatusPintuLokal() {
  if (!LittleFS.exists(FILE_PINTU_STAT)) {
    pintuAktifLokal = true;
    return;
  }
  File f = LittleFS.open(FILE_PINTU_STAT, "r");
  if (!f) {
    pintuAktifLokal = true;
    return;
  }
  String val = f.readStringUntil('\n');
  val.trim();
  f.close();
  pintuAktifLokal = (val != "0");
}

void bunyiPulse(int frekuensiHz, int durasiMs) {
  if (USE_TONE_BUZZER) {
    tone(BUZZER_PIN, frekuensiHz, durasiMs);
    delay(durasiMs);
    noTone(BUZZER_PIN);
  } else {
    digitalWrite(BUZZER_PIN, HIGH);
    delay(durasiMs);
    digitalWrite(BUZZER_PIN, LOW);
  }
}

void bunyiScanMasuk() {
  bunyiPulse(1800, 35);
}

void bunyiDiterima() {
  bunyiPulse(2000, 90);
  delay(60);
  bunyiPulse(2600, 120);
}

void bunyiDitolak() {
  bunyiPulse(400, 650);
}

void buangSisaSerial2() {
  while (Serial2.available() > 0) {
    Serial2.read();
  }
}

void jedaPengamanScan() {
  delay(JEDA_SETELAH_SCAN_MS);
  buangSisaSerial2();
}

String getWaktuWIB() {
  struct tm timeinfo;
  if (!getLocalTime(&timeinfo, 500)) {
    return "";
  }
  char buf[20];
  strftime(buf, sizeof(buf), "%Y-%m-%d %H:%M:%S", &timeinfo);
  return String(buf);
}

String bacaSerial2Bersih() {
  String data = "";
  bool mulaiJson = false;
  int depth = 0;
  unsigned long lastByteTime = millis();

  while (millis() - lastByteTime < 100) {
    while (Serial2.available() > 0) {
      char c = (char)Serial2.read();
      lastByteTime = millis();

      if (c < 32 || c > 126) {
        continue;
      }

      if (!mulaiJson) {
        if (c == '{') {
          mulaiJson = true;
          depth = 1;
          data += c;
        }
      } else {
        data += c;
        if (c == '{') {
          depth++;
        } else if (c == '}') {
          depth--;
          if (depth <= 0) {
            buangSisaSerial2();
            data.trim();
            return data;
          }
        }
      }
    }
  }

  data.trim();
  return data;
}

String ekstrakKodeKaryawan(String rawScan) {
  rawScan.trim();
  if (rawScan.startsWith("{")) {
    String key = "\"employee_code\":";
    int idx = rawScan.indexOf(key);
    if (idx >= 0) {
      int startPos = idx + key.length();
      while (startPos < (int)rawScan.length() &&
             (rawScan.charAt(startPos) == ' ' || rawScan.charAt(startPos) == '"')) {
        startPos++;
      }
      String angka = "";
      while (startPos < (int)rawScan.length() && isDigit(rawScan.charAt(startPos))) {
        angka += rawScan.charAt(startPos);
        startPos++;
      }
      if (angka.length() > 0) {
        return angka;
      }
    }
  }
  return rawScan;
}

bool cekKaryawanLokal(const String& kodeCari, String& namaDitemukan) {
  if (!LittleFS.exists(FILE_KARYAWAN)) {
    return false;
  }
  File f = LittleFS.open(FILE_KARYAWAN, "r");
  if (!f) {
    return false;
  }

  while (f.available()) {
    String line = f.readStringUntil('\n');
    line.trim();
    if (line.length() == 0) continue;

    int komaIdx = line.indexOf(',');
    if (komaIdx <= 0) continue;

    String kodeFile = line.substring(0, komaIdx);
    kodeFile.trim();
    if (kodeFile == kodeCari) {
      namaDitemukan = line.substring(komaIdx + 1);
      namaDitemukan.trim();
      f.close();
      return true;
    }
  }
  f.close();
  return false;
}

String escapeJson(String s) {
  s.replace("\\", "\\\\");
  s.replace("\"", "\\\"");
  s.replace("\n", " ");
  s.replace("\r", " ");
  return s;
}

String buatItemLogJson(const String& waktu, const String& kode, const String& nama, const String& status, const String& ket) {
  String item = "{";
  item += "\"waktu\":\"" + escapeJson(waktu) + "\",";
  item += "\"pintu\":\"" + escapeJson(String(kodePintu)) + "\",";
  item += "\"kode\":\"" + escapeJson(kode) + "\",";
  item += "\"nama\":\"" + escapeJson(nama) + "\",";
  item += "\"status\":\"" + escapeJson(status) + "\",";
  item += "\"keterangan\":\"" + escapeJson(ket) + "\"";
  item += "}";
  return item;
}

void simpanLogGagalKirim(const String& waktu, const String& kode, const String& nama, const String& status, const String& ket) {
  File f = LittleFS.open(FILE_LOG_TEMP, "a");
  if (!f) {
    Serial.println("Gagal membuka /log_pending.csv untuk tulis");
    return;
  }
  String baris = waktu + "|" + String(kodePintu) + "|" + kode + "|" + nama + "|" + status + "|" + ket;
  f.println(baris);
  f.close();
}

void perbaruiStatusPintuDariJson(const String& payload) {
  int arrStart = payload.indexOf("\"pintu_nonaktif\":");
  if (arrStart < 0) return;

  int bracketOpen = payload.indexOf('[', arrStart);
  int bracketClose = payload.indexOf(']', bracketOpen);
  if (bracketOpen < 0 || bracketClose < 0) return;

  String isiArray = payload.substring(bracketOpen + 1, bracketClose);
  String target = "\"" + String(kodePintu) + "\"";
  bool masukDaftarNonaktif = (isiArray.indexOf(target) >= 0);

  bool aktifBaru = !masukDaftarNonaktif;
  if (aktifBaru != pintuAktifLokal) {
    simpanStatusPintuLokal(aktifBaru);
    Serial.print("Status pintu diperbarui dari server: ");
    Serial.println(pintuAktifLokal ? "AKTIF" : "NONAKTIF");
  }
}

void perbaruiCacheKaryawanDariJson(const String& payload) {
  int arrStart = payload.indexOf("\"karyawan_aktif\":");
  if (arrStart < 0) return;

  int bracketOpen = payload.indexOf('[', arrStart);
  int bracketClose = payload.indexOf(']', bracketOpen);
  if (bracketOpen < 0 || bracketClose < 0) return;

  String isiArray = payload.substring(bracketOpen + 1, bracketClose);
  File f = LittleFS.open(FILE_KARYAWAN, "w");
  if (!f) {
    Serial.println("Gagal menulis /karyawan.csv");
    return;
  }

  int pos = 0;
  int jumlah = 0;
  while (pos < (int)isiArray.length()) {
    int objStart = isiArray.indexOf('{', pos);
    if (objStart < 0) break;
    int objEnd = isiArray.indexOf('}', objStart);
    if (objEnd < 0) break;

    String obj = isiArray.substring(objStart, objEnd + 1);

    String kodeVal = "";
    int kIdx = obj.indexOf("\"kode\":");
    if (kIdx >= 0) {
      int p = kIdx + 7;
      while (p < (int)obj.length() && (obj.charAt(p) == ' ' || obj.charAt(p) == '"')) p++;
      while (p < (int)obj.length() && obj.charAt(p) != '"' && obj.charAt(p) != ',' && obj.charAt(p) != '}') {
        kodeVal += obj.charAt(p);
        p++;
      }
      kodeVal.trim();
    }

    String namaVal = "";
    int nIdx = obj.indexOf("\"nama\":");
    if (nIdx >= 0) {
      int q1 = obj.indexOf('"', nIdx + 7);
      if (q1 >= 0) {
        int q2 = obj.indexOf('"', q1 + 1);
        if (q2 >= 0) {
          namaVal = obj.substring(q1 + 1, q2);
        }
      }
    }

    if (kodeVal.length() > 0) {
      f.println(kodeVal + "," + namaVal);
      jumlah++;
    }
    pos = objEnd + 1;
  }

  f.close();
  Serial.println("Data karyawan diperbarui (15m). Total aktif: " + String(jumlah));
}

bool kirimPostKeServer(const String& bodyJson, String& responPayload) {
  if (WiFi.status() != WL_CONNECTED) {
    WiFi.reconnect();
    return false;
  }

  WiFiClientSecure client;
  client.setInsecure();

  HTTPClient http;
  http.setTimeout(5000);
  http.begin(client, syncUrl);
  http.addHeader("Content-Type", "application/json");
  http.addHeader("X-API-KEY", apiKey);

  int httpCode = http.POST(bodyJson);
  if (httpCode == 200) {
    responPayload = http.getString();
    perbaruiStatusPintuDariJson(responPayload);
    http.end();
    return true;
  } else {
    Serial.println("HTTP POST gagal. Kode: " + String(httpCode));
    http.end();
    return false;
  }
}

void kirimLogScanLangsung(const String& waktu, const String& kode, const String& nama, const String& status, const String& ket) {
  String logsJsonArray = "[" + buatItemLogJson(waktu, kode, nama, status, ket);

  if (LittleFS.exists(FILE_LOG_TEMP)) {
    File f = LittleFS.open(FILE_LOG_TEMP, "r");
    if (f) {
      while (f.available()) {
        String line = f.readStringUntil('\n');
        line.trim();
        if (line.length() == 0) continue;

        int p1 = line.indexOf('|');
        int p2 = p1 >= 0 ? line.indexOf('|', p1 + 1) : -1;
        int p3 = p2 >= 0 ? line.indexOf('|', p2 + 1) : -1;
        int p4 = p3 >= 0 ? line.indexOf('|', p3 + 1) : -1;
        int p5 = p4 >= 0 ? line.indexOf('|', p4 + 1) : -1;
        if (p1 < 0 || p2 < 0 || p3 < 0 || p4 < 0 || p5 < 0) continue;

        String w = line.substring(0, p1);
        String k = line.substring(p2 + 1, p3);
        String n = line.substring(p3 + 1, p4);
        String s = line.substring(p4 + 1, p5);
        String c = line.substring(p5 + 1);

        logsJsonArray += "," + buatItemLogJson(w, k, n, s, c);
      }
      f.close();
    }
  }
  logsJsonArray += "]";

  String payload = "";
  if (kirimPostKeServer("{\"logs\":" + logsJsonArray + "}", payload)) {
    Serial.println("Log scan langsung terkirim ke server.");
    if (LittleFS.exists(FILE_LOG_TEMP)) {
      LittleFS.remove(FILE_LOG_TEMP);
    }
  } else {
    Serial.println("Gagal kirim ke server, disimpan ke antrean lokal.");
    simpanLogGagalKirim(waktu, kode, nama, status, ket);
  }
}

void downloadDataKaryawan15Menit() {
  String payload = "";
  if (kirimPostKeServer("{\"logs\":[]}", payload)) {
    perbaruiCacheKaryawanDariJson(payload);
  } else {
    Serial.println("Gagal download data karyawan (15m).");
  }
}

void cekJadwalDownloadKaryawan() {
  unsigned long nowMs = millis();
  if (nowMs - lastEmpDownloadMs >= DOWNLOAD_EMP_INTERVAL_MS) {
    lastEmpDownloadMs = nowMs;
    downloadDataKaryawan15Menit();
  }
}

void bukaPintu() {
  digitalWrite(RELAY_PIN, HIGH);
  bunyiDiterima();
  delay(3000);
  digitalWrite(RELAY_PIN, LOW);
  Serial.println("Pintu kembali terkunci.");
}

void prosesScan(const String& kodeScanAsli, const String& kodeKaryawan) {
  String namaKaryawan = "";
  bool terdaftar = cekKaryawanLokal(kodeKaryawan, namaKaryawan);
  String waktu = getWaktuWIB();

  Serial.println("==========================================");
  Serial.print("Pintu     : ");
  Serial.println(kodePintu);
  Serial.print("Status Pnt: ");
  Serial.println(pintuAktifLokal ? "AKTIF" : "NONAKTIF");
  Serial.print("Kode Scan : ");
  Serial.println(kodeScanAsli);
  Serial.print("Kode Kirim: ");
  Serial.println(kodeKaryawan);

  if (!pintuAktifLokal) {
    Serial.println("STATUS    : GAGAL (PINTU NONAKTIF)");
    Serial.println("Keterangan: Pintu dinonaktifkan dari server/admin");
    Serial.println("==========================================");
    kirimLogScanLangsung(waktu, kodeKaryawan, namaKaryawan, "DENIED", "Pintu sedang nonaktif");
    bunyiDitolak();
  } else if (terdaftar) {
    Serial.println("STATUS    : BERHASIL (AKSES DITERIMA)");
    Serial.print("Karyawan  : ");
    Serial.println(namaKaryawan);
    Serial.println("==========================================");
    kirimLogScanLangsung(waktu, kodeKaryawan, namaKaryawan, "GRANTED", "Akses diberikan via scan QR");
    bukaPintu();
  } else {
    Serial.println("STATUS    : GAGAL (AKSES DITOLAK)");
    Serial.println("Keterangan: Tidak terdaftar sebagai karyawan aktif");
    Serial.println("==========================================");
    kirimLogScanLangsung(waktu, kodeKaryawan, "", "DENIED", "Tidak ada di daftar karyawan aktif");
    bunyiDitolak();
  }

  jedaPengamanScan();
}

void setup() {
  Serial.begin(115200);
  Serial2.begin(9600, SERIAL_8N1, RXD2, TXD2);

  pinMode(RELAY_PIN, OUTPUT);
  digitalWrite(RELAY_PIN, LOW);

  pinMode(BUZZER_PIN, OUTPUT);
  digitalWrite(BUZZER_PIN, LOW);

  if (!LittleFS.begin(true)) {
    Serial.println("Gagal inisialisasi LittleFS!");
  }
  muatStatusPintuLokal();

  WiFi.begin(ssid, password);
  Serial.print("Menghubungkan ke WiFi ");
  Serial.print(ssid);
  unsigned long wifiStart = millis();
  while (WiFi.status() != WL_CONNECTED && (millis() - wifiStart < 15000)) {
    delay(500);
    Serial.print(".");
  }

  if (WiFi.status() == WL_CONNECTED) {
    Serial.println("\nWiFi Terhubung! IP: " + WiFi.localIP().toString());
    configTime(7 * 3600, 0, "pool.ntp.org", "time.google.com");
    downloadDataKaryawan15Menit();
  } else {
    Serial.println("\nWiFi belum terhubung, berjalan dengan cache lokal.");
  }

  lastEmpDownloadMs = millis();
  Serial.print("Kode pintu: ");
  Serial.print(kodePintu);
  Serial.print(" | Status: ");
  Serial.println(pintuAktifLokal ? "AKTIF" : "NONAKTIF");
  Serial.println("Sistem siap scan QR ID Card...");
  bunyiDiterima();
}

void loop() {
  cekJadwalDownloadKaryawan();

  if (Serial2.available() > 0) {
    String qrData = bacaSerial2Bersih();

    if (qrData.length() > 0) {
      String kodeKirim = ekstrakKodeKaryawan(qrData);
      unsigned long now = millis();

      if (kodeKirim == lastKode && (now - lastScanTime) < scanCooldownMs) {
        buangSisaSerial2();
        return;
      }
      lastKode = kodeKirim;
      lastScanTime = now;

      bunyiScanMasuk();
      prosesScan(qrData, kodeKirim);
    }
  }
}
