---
name: ai-server-installation-guide
description: Vollständiges Server-Installations-, Kompilierungs- und Betriebs-Handbuch (Runbook) für die lokale KI-Infrastruktur auf t199.nlserver.net (Ollama mit Gemma 4 26B & 12B Abliterated, whisper.cpp mit Small & Large-v3-Turbo, LiveConfig-Pfade und PHP-8.4-Cronjobs).
usage: 'Wird automatisch angewendet bei Server-Neuinstallationen, Modell-Updates (Ollama / Gemma 4 / Whisper), System-Migrationen, Fehlersuche an whisper.cpp/FFmpeg/Ollama oder Anpassungen der Linux-Serverumgebung auf t199.'
---

# 🛠️ Server-Installations- & Rebuild-Handbuch: Lokale KI-Infrastruktur (`t199.nlserver.net`)

> **Kontext-Referenzen:** Ergänzt `@master.md`, `@documentation-standards.md`, `@server-and-system-environment.md` sowie die Architektur-Dokumentation `@ai-compliance-and-subtitle-pipeline.md`.
> **Zweck:** Exakte Schritt-für-Schritt-Dokumentation aller Server-Dienste, KI-Modelle, Kompilierungs-Befehle, Workarounds und Pfade auf `t199.nlserver.net`, damit das System jederzeit identisch geprüft, erweitert oder reproduziert werden kann.

---

## 1. 🖥️ Zielsystem, Modelle & Verzeichnisstruktur auf `t199`

* **Server:** `t199.nlserver.net` (`91.184.62.199`, Dell PowerEdge R720)
* **CPU:** 2x Intel Xeon E5-2690 v2 @ 3.00GHz (20 physische Kerne / 40 Threads, unterstützt `SSE3`, `SSSE3`, `AVX`, `F16C` – **kein `AVX2`**)
* **RAM:** 64 GiB DDR3 ECC (`64.372 MB` RAM + `65.488 MB` Swap)
* **OS & Laufzeit (aktueller Stand):** **Debian GNU/Linux 11 (Bullseye)**, Kernel `5.10.0-46-amd64`, LiveConfig `2.19.4-release`, produktives PHP **`8.4.28`** (`/opt/php-8.4/bin/php`)

### Wichtige Verzeichnisse & Dienste auf dem Server
Damit die KI-Programme und Sprachmodelle sauber vom Webcode getrennt liegen, aber für den PHP-Webbenutzer (`web1`), die Cronjobs und das AI-Gateway nutzbar sind, ist folgende Struktur aktiv:

| Pfad / Dienst auf `t199` | Beschreibung | Berechtigung / Dienst |
| :--- | :--- | :--- |
| `http://127.0.0.1:11434` (`/usr/local/bin/ollama`) | Lokaler **Ollama-Daemon** (`systemd`-Unit `/etc/systemd/system/ollama.service`, `Nice=15`, `OLLAMA_KEEP_ALIVE=24h`) | `ollama:ollama` |
| `huihui_ai/gemma-4-abliterated:26b` *(in `/usr/share/ollama`)* | **Produktives Hauptmodell für `api/ai_gateway.php` (`16,8 GB`, `25.8B`, `Q4_K_M`, Familie `gemma4`):** Dauerhaft warm im RAM für Pay4Coins-Tickets | `ollama:ollama` |
| `huihui_ai/gemma-4-abliterated:12b` *(in `/usr/share/ollama`)* | **Installiertes schnelleres Zweit-/Fallback-Modell (`7,0 GB`, `11.9B`, `Q4_K_M`, Familie `gemma4`)** | `ollama:ollama` |
| `/var/www/web1/priv/ai/` | Basisverzeichnis für `whisper.cpp` & GGML-Audio-Modelle | `web1:web1` (`755`) |
| `/var/www/web1/priv/ai/whisper.cpp/build/bin/whisper-cli` | Nativ kompiliertes Whisper-Hauptprogramm (`-DGGML_NATIVE=ON`, statisch gelinkt) | `web1:web1` (`755`) |
| `/var/www/web1/priv/ai/models/ggml-small-q5_1.bin` | **Standard-Whisper-Modell (`181 MB`):** Sehr schnell (~20s pro Kurzvideo, ~430 MB RAM), sehr gute DE/EN-Erkennung | `web1:web1` (`644`) |
| `/var/www/web1/priv/ai/models/ggml-large-v3-turbo-q5_0.bin` | **Großes Whisper-Modell (`547 MB`):** Maximale Detailtiefe, ~7× langsamer auf CPU (~900 MB RAM) | `web1:web1` (`644`) |
| `/var/www/web1/tmp/` (bzw. `/var/www/web1/priv/tmp/`) | LiveConfig `TEMP_DIR` – kurzzeitige `.wav`-Dateien, Locks (`erocloud_ai_worker.lock`, `erocloud_ai_gateway_chat.lock`) & Async-Job-State (`ec_ai_jobs/`) | `web1:web1` |
| `/var/www/web1/htdocs/` | EroCloud Webroot (PHP-Anwendung inkl. `api/ai_gateway.php` & `includes/ai_compliance_core.inc.php`) | `web1:web1` |
| `/usr/bin/ffmpeg` | System-FFmpeg zur blitzschnellen Extraktion der `16kHz Mono WAV`-Spur aus `.mp4`-Videos | `root:root` (`755`) |

---

## 2. 🔧 Schritt-für-Schritt Reproduktion der `whisper.cpp`-Installation

> **Hinweis zu Debian 11 (aktueller Stand auf `t199`) vs. Debian 10 (historische Erstinstallation):**
> Auf dem aktuellen **Debian 11 (Bullseye)** bringt das System bereits CMake `3.18+` und GCC `10.2+` mit – dort entfallen die Paketquellen-Umstellung aus Schritt `2.1` sowie der `-lstdc++fs`-Patch aus Schritt `2.3` (ein direktes `cmake -B build -DGGML_NATIVE=ON -DBUILD_SHARED_LIBS=OFF -DCMAKE_BUILD_TYPE=Release && cmake --build build --config Release --target whisper-cli -j 20` genügt). Die untenstehenden Workarounds sind als Referenz erhalten, falls jemals auf einem älteren Legacy-System (Debian 10) gebaut werden muss.

### Schritt 2.1: Build-Tools installieren (bzw. Legacy-Archivquellen nur unter Debian 10)
Da Debian 10 (Buster) offiziell im Archiv-Status ist, schlägt `apt-get update` mit Standard-Quellen (`deb.debian.org`) fehl. Ohne das Betriebssystem zu aktualisieren, werden die Paketquellen sicher auf das offizielle Debian-Archiv umgestellt:

```bash
cp /etc/apt/sources.list /etc/apt/sources.list.bak

cat << 'EOF' > /etc/apt/sources.list
deb http://archive.debian.org/debian/ buster main contrib non-free
deb http://archive.debian.org/debian-security/ buster/updates main contrib non-free
EOF

apt-get -o Acquire::Check-Valid-Until=false update
apt-get install -y build-essential cmake git curl wget
```

### Schritt 2.2: Verzeichnisse anlegen & `whisper.cpp` klonen
```bash
mkdir -p /var/www/web1/priv/ai/models
cd /var/www/web1/priv/ai
git clone https://github.com/ggerganov/whisper.cpp.git
cd /var/www/web1/priv/ai/whisper.cpp
```

### Schritt 2.3: Kompatibilitäts-Patches für Debian 10 (CMake 3.13 & GCC 8.3)
Neuere Versionen von `whisper.cpp` (ab v1.9.x / `ggml 0.26+`) setzen standardmäßig CMake `3.14` voraus und nutzen `std::filesystem` aus C++17. Auf Debian 10 (CMake `3.13.4` und GCC `8.3.0`) sind dafür drei gezielte Anpassungen erforderlich:

```bash
# 1. CMake-Mindestversion von 3.14 auf 3.13 senken und optionale install()-Regeln ohne Zielpfad auskommentieren
find . -name "CMakeLists.txt" -exec sed -i 's/VERSION 3\.14/VERSION 3.13/g' {} +
find . -name "CMakeLists.txt" -exec sed -i 's/install(TARGETS/#install(TARGETS/g' {} +

# 2. CMake-Konfiguration mit nativer CPU-Optimierung (-DGGML_NATIVE=ON) und statischer Verlinkung (-DBUILD_SHARED_LIBS=OFF)
rm -rf build
cmake -B build -DGGML_NATIVE=ON -DBUILD_SHARED_LIBS=OFF -DCMAKE_BUILD_TYPE=Release

# 3. Wichtig bei GCC 8.3: -lstdc++fs ans Ende der Linker-Zeile von whisper-cli anfügen (verhindert undefined reference to std::filesystem)
sed -i 's/$/ -lstdc++fs/' build/examples/cli/CMakeFiles/whisper-cli.dir/link.txt

# 4. Kompilieren mit 20 Threads
cmake --build build --config Release --target whisper-cli -j 20
```

### Schritt 2.4: Whisper-Sprachmodelle (GGML) herunterladen & Rechte setzen
```bash
# 1. Empfohlenes schnelles Modell (181 MB - ca. 7x schneller auf Xeon E5-2690 v2)
wget -O /var/www/web1/priv/ai/models/ggml-small-q5_1.bin https://huggingface.co/ggerganov/whisper.cpp/resolve/main/ggml-small-q5_1.bin

# 2. Optionales großes Modell (547 MB)
wget -O /var/www/web1/priv/ai/models/ggml-large-v3-turbo-q5_0.bin https://huggingface.co/ggerganov/whisper.cpp/resolve/main/ggml-large-v3-turbo-q5_0.bin

# 3. Besitzerrechte für LiveConfig-Webbenutzer (web1) setzen
chown -R web1:web1 /var/www/web1/priv/ai
```

### Schritt 2.5: Funktionstest auf der Konsole
```bash
/var/www/web1/priv/ai/whisper.cpp/build/bin/whisper-cli \
  -m /var/www/web1/priv/ai/models/ggml-small-q5_1.bin \
  -f /var/www/web1/priv/ai/whisper.cpp/samples/jfk.wav \
  -bs 1 -bo 1 -t 16
```
* **Erwartete System-Info in der Ausgabe:**
  `system_info: n_threads = 16 / 40 | CPU : SSE3 = 1 | SSSE3 = 1 | AVX = 1 | F16C = 1 | OPENMP = 1 | REPACK = 1`
* **Gemessene Benchmark-Werte auf `t199` (11 Sek. Audio):**
  * Mit `ggml-large-v3-turbo-q5_0.bin`: `~22,2 Sekunden` (`~900 MB RAM`)
  * Mit `ggml-small-q5_1.bin` (`-bs 1 -bo 1 -t 16`): **`~3,2 Sekunden`** (`~430 MB RAM`)

---

## 3. ⚠️ Wichtige technische Besonderheiten im LiveConfig-Betrieb

1. **`open_basedir` Restriktion unter PHP (Web-FPM/FastCGI):**
   * Im Web-Kontext von LiveConfig darf PHP mittels `file_exists()` nur Pfade innerhalb von `/var/www/web1/` prüfen. Ein direkter Aufruf von `file_exists('/usr/bin/ffmpeg')` liefert daher `false`, obwohl `/usr/bin/ffmpeg` per `exec()` problemlos ausführbar ist!
   * **Gelöst in:** [`includes/ai_compliance_core.inc.php`](file:///c:/xampp/htdocs/EroCloud/includes/ai_compliance_core.inc.php) über die Hilfsfunktion `aic_file_or_exec_exists($path)`, die als Fallback `exec('test -e ... && echo 1')` nutzt.
2. **HTML-Entities in `movies.description` und `movies.title`:**
   * Viele ältere und neue Filmbeschreibungen in der Tabelle `movies` enthalten HTML-Tags (`<p>`) sowie HTML-Entities (`&Uuml;berweisung`, `&auml;`, `&szlig;`).
   * **Gelöst in:** [`includes/ai_compliance_core.inc.php`](file:///c:/xampp/htdocs/EroCloud/includes/ai_compliance_core.inc.php) über `aic_clean_html_text()`, sodass alle Texte vor der Anzeige im ACP und vor dem BRAM-Regex-Scan sauber in echtes UTF-8 dekodiert werden.
3. **PHP Session-Locking bei langen AJAX-Requests:**
   * Da ein kompletter Whisper-Durchlauf im Browser-Batch je nach Filmlänge 20 bis 180 Sekunden dauert, gibt [`acp/includes/ajax/ai_compliance_action.php`](file:///c:/xampp/htdocs/EroCloud/acp/includes/ajax/ai_compliance_action.php) direkt nach der Login-Prüfung (`is_logged_in('acp')`) die Session mit `@session_write_close()` frei.
   * Dadurch können während eines laufenden Whisper-Prozesses weiterhin im 2-Sekunden-Takt Live-Status-Abfragen (`poll_worker_status`) ausgeführt und andere ACP-Seiten ohne Wartezeit geöffnet werden.

---

## 4. ⏱️ Eingerichteter Hintergrund-Cronjob (LiveConfig / PHP `8.4.28`)

* **Cronjob-Skript:** [`cronjobs/ai_compliance_worker.php`](file:///c:/xampp/htdocs/EroCloud/cronjobs/ai_compliance_worker.php) (siehe `@server-and-system-environment.md`)
* **Produktiver LiveConfig-Befehl (alle 2 Minuten unter PHP `8.4.28`):**
  ```bash
  */2 * * * * /opt/php-8.4/bin/php /var/www/web1/htdocs/cronjobs/ai_compliance_worker.php >/dev/null 2>&1
  ```
* **Manueller Test-Aufruf über SSH (ignoriert den Pause-Schalter im ACP durch `--force`):**
  ```bash
  /opt/php-8.4/bin/php /var/www/web1/htdocs/cronjobs/ai_compliance_worker.php --force --limit=1
  ```
* **Schutzmechanismen des Cronjobs:**
  1. **ACP-Hauptschalter (`cron_enabled`):** Liest [`includes/ai_rules/batch_config.json`](file:///c:/xampp/htdocs/EroCloud/includes/ai_rules/batch_config.json). Ist das Häkchen im ACP v2.0 unter `https://acp.erocloud.net/Startseite#/ai-compliance` (Reiter 2 *„Batch- & Cronjob-Steuerung“*) nicht gesetzt, beendet sich der Cronjob sofort ohne Last.
  2. **Exklusives Prozess-Lock (`flock`):** Nutzt `TEMP_DIR/erocloud_ai_worker.lock`. Falls ein vorheriger Whisper-Lauf bei einem 30-Minuten-Video länger als 2 Minuten dauert, bricht der nächste Cron-Aufruf sofort sauber ab – es laufen **niemals** zwei Whisper-Prozesse parallel.
  3. **Vorrang für Video-Konvertierung (`pause_on_ffmpeg_convert`):** Prüft `SELECT COUNT(*) FROM movies WHERE convert_status = '1'`. Sobald `convert_movie.php` ein neues Video konvertiert, wartet der KI-Worker automatisch.
  4. **Stummfilm- & Fehler-Toleranz:** Hat ein Video keine Tonspur (`subtitle_status = 3`) oder fehlt die `.mp4`-Datei (`subtitle_status = 4`), wird trotzdem die BRAM-Textprüfung über Titel/Beschreibung ausgeführt und das Video als verarbeitet markiert, damit die Warteschlange niemals blockiert.

---

## 5. 🧠 Ollama- & Gemma-4-Installation (`26B` & `12B` Abliterated) ohne `ollama.com`

Da `ollama.com` (inkl. `registry.ollama.ai`) Zugriffe aus dem Rechenzentrum (`91.184.x.x`) per Cloudflare blockiert, erfolgt die Installation und das Nachziehen von Modellen auf `t199.nlserver.net` **100 % ohne `ollama.com`** direkt über **GitHub Releases** (`github.com/ollama/ollama`) und **HuggingFace** (`hf.co/...`):

```bash
# 1. zstd installieren (zum Entpacken des offiziellen GitHub-Archivs)
apt-get update && apt-get install -y zstd curl ca-certificates

# 2. Ollama Binary direkt von GitHub Releases herunterladen & nach /usr/local entpacken
curl -fL https://github.com/ollama/ollama/releases/latest/download/ollama-linux-amd64.tar.zst -o /tmp/ollama-linux-amd64.tar.zst
tar --use-compress-program=unzstd -xf /tmp/ollama-linux-amd64.tar.zst -C /usr/local
ln -sf /usr/local/bin/ollama /usr/bin/ollama
rm -f /tmp/ollama-linux-amd64.tar.zst

# 3. Systembenutzer & Systemd-Service mit MemoryMax=28G (ausgelegt für das 26B-Modell mit 16,8 GB + KV-Cache,
#    wobei auf dem 64-GB-Server weiterhin ~46,8 GB RAM frei bleiben), Nice=15 (FFmpeg-Vorrang) und 24h Keep-Alive
id -u ollama &>/dev/null || useradd -r -s /bin/false -U -m -d /usr/share/ollama ollama

cat << 'EOF' > /etc/systemd/system/ollama.service
[Unit]
Description=Ollama Service (Local AI)
After=network-online.target

[Service]
ExecStart=/usr/local/bin/ollama serve
User=ollama
Group=ollama
Restart=always
RestartSec=3
Environment="PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
Environment="OLLAMA_HOST=127.0.0.1:11434"
Environment="OLLAMA_KEEP_ALIVE=24h"
Environment="OLLAMA_NUM_PARALLEL=1"
Environment="OLLAMA_MAX_LOADED_MODELS=1"
MemoryMax=28G
Nice=15
IOSchedulingClass=best-effort
IOSchedulingPriority=6

[Install]
WantedBy=default.target
EOF

systemctl daemon-reload
systemctl enable --now ollama
sleep 2

# 4A. Produktives Haupt-/Standardmodell: Gemma 4 26B-A4B MoE Abliterated (25.8B, Q4_K_M, ~16,8 GB) von HuggingFace (hf.co)
#     Hinweis: In api/ai_gateway.php als default_model ('huihui_ai/gemma-4-abliterated:26b') hinterlegt!
ollama pull hf.co/huihui-ai/Huihui-gemma-4-26B-A4B-it-qat-q4_0-unquantized-abliterated-GGUF:latest
ollama cp hf.co/huihui-ai/Huihui-gemma-4-26B-A4B-it-qat-q4_0-unquantized-abliterated-GGUF:latest huihui_ai/gemma-4-abliterated:26b
ollama rm hf.co/huihui-ai/Huihui-gemma-4-26B-A4B-it-qat-q4_0-unquantized-abliterated-GGUF:latest

# 4B. Schnelles Zweit-/Fallback-Modell: Gemma 4 12B Abliterated (11.9B, Q4_K_M, ~7,0 GB) von HuggingFace (hf.co)
ollama pull hf.co/huihui-ai/Huihui-gemma-4-12B-it-qat-q4_0-unquantized-abliterated-GGUF:latest
ollama cp hf.co/huihui-ai/Huihui-gemma-4-12B-it-qat-q4_0-unquantized-abliterated-GGUF:latest huihui_ai/gemma-4-abliterated:12b
ollama rm hf.co/huihui-ai/Huihui-gemma-4-12B-it-qat-q4_0-unquantized-abliterated-GGUF:latest

# 5. Installierte Modelle & aktuell warm im RAM geladenes Modell prüfen
ollama list
ollama ps
```

### Live-Diagnose ohne SSH direkt über das EroCloud AI-Gateway
Der aktuelle Live-Status von `t199` (installierte Ollama-Modelle, `running_models` im RAM, freier Server-RAM, CPU-Load sowie FFmpeg-/Whisper-Ampel) lässt sich jederzeit read-only über den `models`- bzw. `status`-Endpunkt von [`api/ai_gateway.php`](file:///c:/xampp/htdocs/EroCloud/api/ai_gateway.php) abfragen:

```powershell
$headers = @{ 'X-AI-Api-Key' = '<API_KEY_AUS_AI_GATEWAY>' }
Invoke-RestMethod -Uri 'https://api.erocloud.net/ai_gateway.php?action=models' -Headers $headers | ConvertTo-Json -Depth 6
```
