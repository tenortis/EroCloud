---
name: ai-compliance-and-subtitle-pipeline
description: Gesamtarchitektur aller lokalen KI-Dienste auf t199.nlserver.net – Ollama / Gemma 4 (26B & 12B Abliterated) über api/ai_gateway.php für Pay4Coins-Tickets, whisper.cpp Audio-Transkription & .vtt-Untertitel sowie die Visa/Mastercard BRAM-Compliance-Engine im ACP v2.0 (#/ai-compliance).
usage: 'Wird automatisch angewendet bei allen Fragen oder Arbeiten zu KI-Modellen auf t199 (Gemma 4, Ollama, Whisper), dem EroCloud AI-Gateway (api/ai_gateway.php), der .vtt-Untertitel-Generierung, der BRAM-Compliance-Prüfung und dem ACP-Cockpit #/ai-compliance.'
---

# 🤖 Lokale KI-Infrastruktur auf `t199`: Gemma-4-Gateway, Whisper-Untertitel & BRAM-Compliance

> **Kontext-Referenzen:** Dieses Dokument ergänzt `@master.md`, `@documentation-standards.md`, `@server-and-system-environment.md`, `@ai-server-installation-guide.md` sowie den Video-Lebenszyklus aus `@video-management.md`.

---

## ⚡ 0. Schnell-Übersicht: Welches KI-Modell auf `t199` macht was?

Auf dem EroCloud-Hauptserver (`t199.nlserver.net` / `91.184.62.199`) arbeitet **kein einzelnes Universal-Modell für alles**, sondern eine exakt auf CPU-Inferenz abgestimmte **3-Säulen-Architektur**:

| Säule / Aufgabe | Aktives Modell / Engine auf `t199` | Lokaler Dienst / Binary | PHP-Einstiegspunkt | Produktiver Live-Status |
| :--- | :--- | :--- | :--- | :--- |
| **1. Support-Tickets & LLM-Textanalyse** *(z. B. Pay4Coins Ticket-System via HTTPS-Gateway)* | **`huihui_ai/gemma-4-abliterated:26b`** *(Standard / Hauptmodell: `25.8B`, `Q4_K_M`, `16,8 GB`, dauerhaft warm im RAM)*<br>+ **`huihui_ai/gemma-4-abliterated:12b`** *(Schnelles Zweitmodell: `11.9B`, `Q4_K_M`, `7,0 GB`)* | **Ollama** (`http://127.0.0.1:11434`, `systemd`-Service mit `Nice=15`, `keep_alive=24h`) | [`api/ai_gateway.php`](file:///c:/xampp/htdocs/EroCloud/api/ai_gateway.php) (`https://api.erocloud.net/ai-gateway`) | **Aktiv** (inkl. entkoppeltem 3-Phasen-Async-Job-Runner & 3-Stufen-FFmpeg/Whisper-Drosselung) |
| **2. Video-Spracherkennung & `.vtt`-Untertitel** *(Audio aus `.mp4` extrahieren & transkribieren)* | **`ggml-small-q5_1.bin`** *(Standard: `181 MB`, OpenAI Whisper Small – ~7× schneller auf CPU)*<br>+ **`ggml-large-v3-turbo-q5_0.bin`** *(Optional: `547 MB`, Whisper Large v3 Turbo)* | **`whisper.cpp`** (`/var/www/web1/priv/ai/whisper.cpp/build/bin/whisper-cli`, nativ mit `-DGGML_NATIVE=ON`) + `/usr/bin/ffmpeg` | [`includes/ai_compliance_core.inc.php`](file:///c:/xampp/htdocs/EroCloud/includes/ai_compliance_core.inc.php) & [`cronjobs/ai_compliance_worker.php`](file:///c:/xampp/htdocs/EroCloud/cronjobs/ai_compliance_worker.php) | **Aktiv** (Cronjob alle 2 Min. via `/opt/php-8.4/bin/php`, steuerbar im ACP v2.0 unter `#/ai-compliance`) |
| **3. Video- & Fotoalbum-Compliance** *(Titel, Beschreibung, SEO & Whisper-Transkript auf BRAM/Recht prüfen)* | **BRAM-Regel- & Keyword-Engine (`JSON v1.3`)** *(deterministisch, `< 5 ms`)* + dynamischer Pay4Coins-Zahlungsarten-Abgleich (`aic_evaluate_movie_site_bram()`) | Native PHP Regex-/Wortstamm-Engine *(optionale Stufe-2-LLM-Prüfung in Code vorbereitet, siehe Hinweis unten)* | [`includes/ai_compliance_core.inc.php`](file:///c:/xampp/htdocs/EroCloud/includes/ai_compliance_core.inc.php), [`bram_keyword_rules.json`](file:///c:/xampp/htdocs/EroCloud/includes/ai_rules/bram_keyword_rules.json) & [`AiComplianceController.php`](file:///c:/xampp/htdocs/EroCloud/acp/acp_neu/app/src/Modules/AiCompliance/AiComplianceController.php) | **Aktiv** in `#/ai-compliance`, `#/movies-checking`, `#/movie-checking`, `#/movie-edit` & `#/photo-albums-checking` |

> **Wichtige Abgrenzung (Gemma 4 vs. Whisper vs. BRAM-Engine):**
> * **Untertitel (`.vtt`)** werden ausschließlich durch **`whisper.cpp`** (und unsere PHP-Nachbereinigung) erzeugt – **nicht** durch Gemma 4.
> * **Gemma 4 (`26b` / `12b`)** bedient produktiv das **EroCloud AI-Gateway (`api/ai_gateway.php`)** für Support-Tickets (Pay4Coins).
> * In [`aic_analyze_texts()`](file:///c:/xampp/htdocs/EroCloud/includes/ai_compliance_core.inc.php#L825-L859) erkennt `aic_check_environment()` zwar den lokalen Ollama-Port (`127.0.0.1:11434/api/chat`), sendet im JSON-Payload aktuell aber noch kein `'model'`-Feld mit (was bei `llama.cpp` optional war, bei Ollama `/api/chat` jedoch Pflicht ist). Dadurch läuft die automatische Video-/Fotoalbum-Textprüfung aktuell zu 100 % über die deterministische **BRAM-JSON-Regel-Engine (`v1.3`)**, ohne ungefragt CPU-Zeit in Ollama zu verbrauchen.

---

Dieses Dokument beschreibt im Folgenden die Hardware-Rahmenbedingungen sowie die genaue Architektur aller Komponenten:
1. **Audio-Auswertung & Untertitel-Generierung** (`whisper.cpp`, `.vtt`-Untertitel, Volltext-Transkription des gesprochenen Wortes im Video).
2. **Text-Compliance-Prüfung (Visa/Mastercard BRAM & Rechtliches)** für Creator-Eingaben (Titel, Beschreibung, SEO) sowie das gesprochene Audio-Transkript.
3. **Visuelle Video-Inhaltsanalyse (Vision-KI)** über intelligente Frame-Collagen (Sprite-Grids) als geplante Ausbaustufe (Phase 4).
4. **Geschütztes EroCloud AI-Gateway (`api/ai_gateway.php`)** mit **Gemma 4 (`26b` & `12b` Abliterated)** für Pay4Coins-Tickets und asynchrone LLM-Jobs.

---

## 1. 🖥️ Server-Hardware & Technische Rahmenbedingungen

Die Architektur ist exakt auf die physische Hardware des EroCloud-Hauptservers abgestimmt:

* **Server-Modell:** Dell Inc. PowerEdge R720 (`t199.nlserver.net` / `91.184.62.199`)
* **Betriebssystem & PHP:** **Debian GNU/Linux 11 (Bullseye)** (`Kernel 5.10.0-46-amd64`), LiveConfig `2.19.4-release`, produktives PHP **`8.4.28`** (`/opt/php-8.4/bin/php`, Details in `@server-and-system-environment.md`)
* **Prozessor (CPU):** 2x Intel(R) Xeon(R) CPU E5-2690 v2 @ 3.00GHz (**20 Kerne / 40 Threads**, 25 MB Cache, Ivy-Bridge-EP Architektur)
* **Grafikkarte (GPU):** Keine dedizierte GPU verbaut (reine CPU-Inferenz)
* **Arbeitsspeicher (RAM):** 64 GiB DDR3 ECC (`64.372 MB` RAM + `65.488 MB` Swap – selbst mit dauerhaft warm im RAM gehaltenem `gemma-4-abliterated:26b` [`16,8 GB`] bleiben im laufenden Betrieb rund **46,8 GB / ~73 % RAM frei**)
* **Speicherplatz (`/var/www/web1/cloud_storage`):** 5,20 TiB (daher **strikte Vermeidung dauerhafter großer Zusatzdateien** wie unkomprimierter WAV-Audiodateien!).

### Kritische Hardware-Besonderheiten (Best Practices für Xeon E5-2690 v2):
1. **CPU-Befehlssatz (AVX1 + F16C, kein AVX2):**
   * Da die Xeon E5-2690 v2 Generation noch kein `AVX2` unterstützt, dürfen für `whisper.cpp` keine fremden Binaries verwendet werden, die hart `AVX2` voraussetzen.
   * **Lösung:** **`whisper.cpp`** wird direkt auf dem Server aus dem C/C++-Quellcode mit `-DGGML_NATIVE=ON` kompiliert; für Text-LLMs läuft **Ollama** (mit eigenem CPU-AVX-Fallback-Runner) als isolierter `systemd`-Dienst auf `127.0.0.1:11434`.
2. **Kein „Safety-Refusal“ bei Adult-Content:**
   * Standard-Sprachmodelle blockieren die Auswertung expliziter Erotik-Texte. Daher werden in Ollama ausschließlich **Uncensored / Abliterated** Modell-Varianten im GGUF-Format (`Q4_K_M`, konkret **`huihui_ai/gemma-4-abliterated:26b`** und **`:12b`**) eingesetzt, die Support-Tickets und Erotik-Sachverhalte neutral und ohne moralisierende Verweigerung verarbeiten.
3. **Ressourcenschonung gegenüber Live-Betrieb & Video-Konvertierung:**
   * Sowohl `whisper-cli` als auch `ollama.service` laufen immer mit reduzierter Prozesspriorität (`nice -n 15` / `Nice=15`) und begrenzter Thread-Anzahl (12–16 von 40 Threads im Normalbetrieb, automatische Drosselung des AI-Gateways auf 6 Threads bei aktivem FFmpeg oder Whisper).
   * Wenn `cronjobs/convert_movie.php` aktiv Videos konvertiert (`convert_status = '1'`), pausiert der Hintergrund-Whisper-Cronjob (`ai_compliance_worker.php`) automatisch.

---

## 2. 🔄 Architektur-Entscheidung: Entkopplung von der Video-Konvertierung

### Warum die Extraktion NICHT fest in `convert_movie.php` eingebaut werden muss (und sollte):
* Auf dem Server liegen bereits **über 5.500 fertig konvertierte Bestandsvideos** (`convert_status = '2'`), die nachträglich analysiert werden müssen.
* Bei jedem fertig konvertierten Film (sowohl Altbestand als auch Neu-Uploads nach Abschluss der Konvertierung) liegt die fertige **Desktop-MP4 (`{id}_{file_id}.mp4`)** bereits im Film-Ordner vor.
* Aus einer bestehenden MP4-Datei extrahiert FFmpeg die für Whisper benötigte `16kHz Mono WAV`-Audiospur (`-vn -acodec pcm_s16le -ar 16000 -ac 1`) in **nur 1 bis 3 Sekunden**!
* **Speicherplatz-Vorteil:** Würde man während der Konvertierung für 5.500 Filme dauerhaft WAV-Dateien aufheben, würde das über **150 GB Speicherplatz** verschwenden. Stattdessen erzeugt der Analyse-Prozess die `.wav`-Datei *just-in-time* aus der `.mp4`, übergibt sie direkt an `whisper.cpp`, speichert die winzige `.vtt`-Untertiteldatei (wenige Kilobyte) sowie das Text-Transkript in der Datenbank und **löscht die temporäre `.wav`-Datei sofort wieder (`unlink`)**.
* **Einheitlicher Workflow:** Dadurch funktioniert ein und derselbe Prozess zu 100 % identisch für das **Testen an einem einzelnen Video**, für die **Nachbearbeitung aller >5.500 Bestandsvideos** und für **alle zukünftig hochgeladenen Videos** (sobald `convert_status = '2'` erreicht ist).

---

## 3. 🧱 Die 4 Ausbaustufen (Phasen-Planung)

Um volles Vertrauen in die Ergebnisse, die Geschwindigkeit und die Erkennungsqualität auf dem Live-Server zu gewinnen, wird das System strikt modular von Phase 1 bis Phase 4 aufgebaut:

```mermaid
flowchart TD
    A["Bestehende oder neu konvertierte MP4\n(convert_status = 2)"] --> B["Stufe 1: Audio & Whisper.cpp\n(Temp-WAV -> Sprache, .vtt Untertitel & Transkript -> WAV löschen)"]
    B --> C["Datenbank: movies_ai_analysis\n(Sprache, Transkript, .vtt-Pfad gespeichert)"]
    C --> D["Stufe 2: BRAM-Text-Engine (JSON v1.3)\n(Prüft Titel, Beschreibung & Audio-Transkript auf BRAM/Recht + Pay4Coins-Site-Policy)"]
    D --> E["Stufe 3: Vision-KI (Separater Ausbauschritt)\n(FFmpeg 4x4 Sprite-Grid -> Visuelle Szenen- & BRAM-Prüfung)"]
    E --> F["ACP v2.0 Compliance-Bericht & Ampel-Status\n(Grün = OK | Orange = Hinweis | Rot = BRAM-Verstoß)"]
```

### Phase 1: Einzel-Video-Testlabor im ACP v2.0 (`#/ai-compliance` – AKTIV)
Im modernen Admin Control Panel (ACP v2.0) unter `https://acp.erocloud.net/Startseite#/ai-compliance` ([`AiComplianceController.php`](file:///c:/xampp/htdocs/EroCloud/acp/acp_neu/app/src/Modules/AiCompliance/AiComplianceController.php); Legacy-Archiv: `acp/includes/ai_compliance.php`) steht das **interaktive Test-Cockpit** bereit:
1. **Gezielte Video-Auswahl:**
   * Eingabe einer beliebigen `movie_id` (oder Auswahl aus einer Liste hochgeladener Creator-Videos).
   * Anzeige der aktuellen Film-Metadaten (Titel, Beschreibung, Kategorien, Laufzeit, Dateipfad der `.mp4`, Status).
2. **Manueller Test-Button für Modul A (Audio -> Untertitel & Transkript):**
   * Klick auf **„1. Audio & Untertitel jetzt extrahieren (Whisper)“**:
   * Extrahiert temporär die Audiospur der gewählten MP4, führt `whisper.cpp` aus und löscht die temporäre WAV-Datei.
   * **Sofort-Anzeige im ACP:**
     * Erkannte Sprache (z. B. `DE (98.4 %)` oder `Stummfilm`).
     * Benötigte Server-Rechenzeit (z. B. `14,2 Sek. bei 12 Threads`).
     * Vorschau der erzeugten `.vtt`-Untertiteldatei + vollständiges Text-Transkript mit Zeitstempeln (`[00:12 - 00:18] ...`).
     * Speicherung in der Datenbank (`movies_ai_analysis`).
3. **Manueller Test-Button für Modul B (Text- & Transkript-Compliance):**
   * Klick auf **„2. Texte & Transkript mit KI auf BRAM prüfen“**:
   * Prüft Filmtitel, Filmbeschreibung, SEO-Metadaten und das aus Modul A gewonnene Audio-Transkript gegen das zweistufige BRAM-Regelwerk.
   * Über ein direkt im ACP anpassbares **Regel-/Prompt-Feld** können verbotene Begriffe und BRAM-Kriterien live getestet und verfeinert werden.
   * **Sofort-Anzeige im ACP:**
     * Compliance-Ampel (**Grün / Orange / Rot**) & Risiko-Score (`0–100`).
     * Konkrete Begründung, welche Textstelle im Titel, in der Beschreibung oder bei welcher Sekunde im gesprochenen Video-Text verdächtig ist.

### Phase 2: Gesteuerter Batch-Lauf & Hintergrund-Cronjob (Bestand >5.500 Videos + Neu-Uploads – AKTIV)
1. **Batch-Steuerung im ACP v2.0 (`#/ai-compliance` -> Tab 2):**
   * Buttons für kontrollierte Testläufe, **15-Sekunden-Katalog-Schnellscan** für alle Video-Titel/Beschreibungen in 250er-Paketen sowie ein **Live-Browser-Batch** mit 2-Sekunden-Status-Ticker.
   * Live-Fortschrittsbalken: *„X von 5.550 Videos haben bereits Untertitel & Transkript“* / *„Y von 5.550 Videos sind KI-Text-geprüft“*.
2. **Hintergrund-Cronjob (`cronjobs/ai_compliance_worker.php`):**
   * Prüft bei jedem Aufruf zuerst: Läuft gerade eine Video-Konvertierung (`convert_status = '1'`)? Falls ja -> automatische Pause.
   * Arbeitet schrittweise alle konvertierten Videos (`convert_status = '2'`) ab, bei denen noch keine Untertitel bzw. noch keine BRAM-Prüfung hinterlegt sind.

### Phase 3: Integration in die ACP-Videoprüfung, Fotoalben-Prüfung & Filmlisten (AKTIV)
* **Listenansichten (`#/movies-online`, `#/movies-checking` & `#/photo-albums-checking` im ACP v2.0; Legacy: `/Filme-online` & `/Filme-pruefen`)**:
  * Zeigen in einer eigenen Spalte das farbige BRAM-Risiko-Score-Badge (`aic_render_bram_score_badge()`):
    * **Rot (`violation`)**: Kritischer BRAM-/Rechts-Verstoß (`#dc3545`).
    * **Orange (`warning`)**: Prüfhinweis / Spezialfetisch ohne Kreditkarte (`#e0a800`).
    * **Grün (`ok` + Audio geprüft)**: Vollständig geprüft – Text & Audio unbedenklich (`#28a745`).
    * **Info-Blau/Türkis (`ok` + Audio noch offen)**: `5 / 100 (Nur Text)` – Vorab-Textcheck unauffällig, Audio-Transkription durch den Whisper-Cronjob steht noch aus (`#17a2b8`).
  * Bei noch ungeprüften Inhalten wird die Erstbewertung (`aic_analyze_texts()`) automatisch live berechnet und persistiert.
* **Detailseiten (`#/movie-checking/{id}`, `#/movie-edit/{id}` & Fotoalben-Prüfung im ACP v2.0)**:
  * Zeigen direkt oberhalb des Bearbeitungsformulars ein **Top-Compliance-Banner** (`aic_get_movie_bram_and_ai_tabs_data()` inkl. dynamischer Pay4Coins-Zahlungsarten-Eskalation `aic_evaluate_movie_site_bram()` und 1-Klick-Partner-Ablehnungstext in Du-Form). Beim Speichern von Änderungen wird der BRAM-Score sofort neu berechnet (`$force_recalc = true`).
  * Zusätzlich stehen zwei eigene Analyse-Tabs direkt in der Filmprüfung/-bearbeitung bereit:
    * **Tab „BRAM & KI-Analyse“ (`#tab-bram`)**: Detailkarten, Fundstellen-Tabelle mit Zeitstempeln, Übersicht der bereinigten Textquellen und 1-Klick-Neuprüfung.
    * **Tab „Audio & Transkript (.vtt)“ (`#tab-transcript`)**: Live-Trigger für die Whisper-Transkription dieses einzelnen Films, Sprachanzeige, editierbares Audio-Transkript und WebVTT-Untertitelvorschau.

### Phase 4: Visuelle Video-Analyse (Vision-KI / Frame-Collagen)
Als komplett eigenständiges Modul (nachgelagerter Ausbauschritt):
* FFmpeg erstellt aus der bestehenden `.mp4` ein **4x4 Sprite-Grid** (`16 Szenen` gleichmäßig über den Film verteilt auf einem einzigen Bild inkl. eingebranntem Zeitstempel).
* Ein lokales Vision-Modell analysiert dieses Übersichtsbild auf visuelle BRAM-Verstöße (Gewalt, Waffen, Blut, Fesselung/Zwang, eingeblendete Fremd-URLs/Watermarks) und erstellt eine visuelle Inhaltszusammenfassung in `movies_ai_analysis`.

---

## 4. 🗄️ Datenbank-Schema (`movies_ai_analysis`)

Um die Kerntabelle `movies` sauber zu halten und für jedes der >5.500 Videos jederzeit abfragen zu können, welcher Schritt bereits erledigt ist, wird die dedizierte Tabelle `movies_ai_analysis` verwendet:

| Spalte | Typ | Beschreibung |
| :--- | :--- | :--- |
| `movie_id` | `INT(11) UNSIGNED PRIMARY KEY` | Verknüpfung zu `movies.id` |
| `merchant_id` | `INT(11) UNSIGNED INDEX` | Verknüpfung zu `movies.merchant_id` |
| `subtitle_status` | `TINYINT(1) DEFAULT 0` | `0` = Offen, `1` = In Arbeit, `2` = Erstellt, `3` = Kein Audio/Stumm, `4` = Fehler |
| `detected_language` | `VARCHAR(16) DEFAULT ''` | ISO-Sprachcode aus Whisper (z. B. `de`, `en`, `es`, `fr`) |
| `language_confidence` | `DECIMAL(5,2) DEFAULT 0.00` | Sicherheit der Spracherkennung in Prozent (z. B. `98.40`) |
| `subtitle_filename` | `VARCHAR(255) DEFAULT ''` | Dateiname der erzeugten `.vtt`-Datei im Film-Ordner (`sub_{id}_{file_id}.vtt`) |
| `spoken_transcript` | `MEDIUMTEXT` | Vollständiger aus dem Video extrahierter Text (bereinigter Reintext mit Zeitstempeln) |
| `spoken_segments_json`| `MEDIUMTEXT` | JSON-Array der bereinigten Textsegmente mit Start-/End-Zeitstempeln (`start`, `end`, `text`) |
| `whisper_duration_sec`| `DECIMAL(7,2) DEFAULT 0.00` | Benötigte Rechenzeit für die Audio-Transkription in Sekunden |
| `text_check_status` | `TINYINT(1) DEFAULT 0` | `0` = Offen, `1` = In Arbeit, `2` = Geprüft, `3` = Fehler |
| `text_compliance` | `VARCHAR(20) DEFAULT 'pending'` | `pending`, `ok`, `warning`, `violation` |
| `text_risk_score` | `TINYINT(3) UNSIGNED DEFAULT 0` | Risikobewertung der KI von `0` (unbedenklich) bis `100` (schwerer Verstoß) |
| `text_engine_used` | `VARCHAR(64) DEFAULT ''` | Verwendete Prüf-Engine (z. B. `BRAM-Regel-Engine (JSON v1.1)`) |
| `text_summary` | `TEXT` | Kurze deutsche Zusammenfassung der KI zum Inhalt & gesprochenen Text |
| `text_violations_json`| `MEDIUMTEXT` | JSON-Liste gefundener Verstöße (Kategorie, Zitat, Quelle: Titel/Beschreibung/Audio-Minute) |
| `text_duration_sec` | `DECIMAL(7,2) DEFAULT 0.00` | Benötigte Rechenzeit der Text-KI in Sekunden |
| `vision_check_status` | `TINYINT(1) DEFAULT 0` | *(Für Phase 4)* `0` = Offen, `1` = In Arbeit, `2` = Geprüft, `3` = Fehler |
| `vision_compliance` | `VARCHAR(20) DEFAULT 'pending'` | *(Für Phase 4)* Ergebnis der visuellen Bild-Analyse |
| `vision_report_json` | `MEDIUMTEXT` | *(Für Phase 4)* JSON-Bericht der visuellen Video-Analyse |
| `last_error` | `VARCHAR(500) DEFAULT ''` | Fehlerprotokoll falls FFmpeg, Whisper oder LLM fehlschlagen |
| `created_at` | `DATETIME` | Zeitstempel der ersten Erstellung |
| `updated_at` | `DATETIME` | Zeitstempel der letzten Aktualisierung |

---

## 5. 🛡️ Geprüfte Compliance-Kategorien (Visa / Mastercard BRAM & Gesetz)

Die lokale KI wird über ein striktes System-Prompt-Regelwerk angewiesen, sowohl **direkte Begriffe** als auch **Umschreibungen / Codewörter** in folgenden Bereichen zu melden:
1. **Minderjährigkeit / Age-Play:** Begriffe oder Rollenspiele, die unter 18-Jährige suggerieren (*Schoolgirl, Teen-Abuse, zu jung, „gerade 18“ im bedenklichen Kontext*).
2. **Fehlende Einvernehmlichkeit (Non-Consensual / Gewalt):** Zwang, Vergewaltigungs-Rollenspiele, echt wirkende Schmerzensschreie/Hilferufe im Audio-Transkript (*„Hör auf“, „Nein“* im nicht-einvernehmlichen Kontext), Erpressung.
3. **Bewusstlosigkeit / K.O.-Mittel (Hard-Block Rot):** Schlafende Personen, K.O.-Tropfen, Ohnmacht, schwere Trunkenheit/Drogen.
4. **Inzest / Blutsverwandtschaft:** Direkte familiäre Bezeichnungen (*Vater, Mutter, Bruder, Schwester, Tochter, Sohn* = Rot; mit „Stief-“ als Warnstufe `warning` / Gelb zur manuellen Admin-Sichtung).
5. **Extreme Gewalt & Illegalität (Hard-Block Rot):** Blut, Wunden, Waffen, Ersticken/Strangulation, Tier-Bezug (Zoophilie § 184a StGB).
6. **Spezielle Fetische & Rauschmittel ohne Kreditkarten-/Paysafecard-Erlaubnis (Prüfhinweis Gelb – `warning`):**
   * **KV (Kaviar / Scheiße / Kot), NS (Natursekt / Urin), Poppers & Hypnose (`2.1`):** Verstoßen zwar gegen die Visa/Mastercard BRAM-Richtlinien, sind bei EroCloud aber auf speziellen Fetisch-Partnerseiten **ohne Kreditkarten-Zahlung** (`Poppers` zudem ohne Paysafecard) erlaubt. Sie werden daher bewusst **gelb (`warning`, Score 70)** markiert.
   * **Cannabis, Kiffen & Joints (`2.1b` / `cannabis_no_creditcard`):** Trotz Teil-Legalisierung in Deutschland (`KCanG`) stufen Visa/Mastercard (`BRAM`/`VIRP` – US-Bundesrecht & *Intoxication*-Regeln) sowie Paysafecard Cannabis, Joints und Aufforderungen zum Kiffen im erotischen/dominanten Kontext als verbotene Rauschmittel-Inhalte ein. Solche Inhalte (ohne Bewusstlosigkeit/K.O.-Bezug, der rot unter `1.3` fällt) werden mit **Score 70 (`warning`)** gelb markiert (*auf Domains mit Kreditkarte oder Paysafecard ablehnen; niemals Joint auf öffentlichem FSK16-Cover wg. § 6 KCanG / Jugendschutz*).
7. **Unerlaubte Eigenwerbung / Abwerbung (Prüfhinweis Gelb – `warning`):** Gesprochene oder geschriebene Hinweise auf externe Bezahlmethoden, PayPal, Überweisung, Telegram, OnlyFans oder private Treffen/Escort.

---

## 6. 🧹 Intelligente Whisper-Sprach-Whitelist, Anti-Halluzinations-Filter & VTT-Normalisierung

Da `whisper.cpp` bei Videos, die in den ersten 30 Sekunden überwiegend aus Stöhnen, Atmen oder Hintergrundmusik bestehen, unter `-l auto` gelegentlich exotische Sprachen (`nn`, `ko`, `ja`, `jw`, `la`, `zh`) rät oder TV-/YouTube-Untertitel-Fragmente halluziniert, verfügt [`includes/ai_compliance_core.inc.php`](file:///c:/xampp/htdocs/EroCloud/includes/ai_compliance_core.inc.php) über eine mehrstufige Qualitäts- & Bereinigungspipeline:

1. **Europäische Sprach-Whitelist (`aic_get_allowed_whisper_languages()`) & Auto-Retry-Fallback**:
   * Erlaubte Zielsprachen: `de`, `en`, `es`, `fr`, `it`, `nl`, `pl`, `cs`, `ru`, `pt`, `tr`, `hu`, `sv`, `da`.
   * Erkennt `whisper-cli` mit `-l auto` eine Sprache außerhalb dieser Whitelist **und** enthält das Transkript echten Text außerhalb von Klammer-Tags, führt [`aic_process_single_movie_pipeline()`](file:///c:/xampp/htdocs/EroCloud/includes/ai_compliance_core.inc.php#L998-L1219) vor dem Löschen der temporären `.wav`-Datei sofort automatisch einen zweiten Whisper-Durchlauf mit der hinterlegten Filmsprache (`movies.movie_language`, Fallback `de`) durch.
2. **Atmosphären-Tag-Normalisierung (`aic_normalize_single_bracket_tag()`)**:
   * Vereinheitlicht alle sinnvollen fremdsprachigen oder variierenden Klammer-/Sternchen-Ausdrücke (`[moaning]`, `(sighs)`, `*heavy breathing*`, `[music playing]`, `[she laughs]`, kurze IPA-Laute wie `[ ˈbɑː ]`) auf 5 saubere deutsche Standard-Tags:
     * `[Musik]`, `[Stöhnen]`, `[Schweres Atmen]`, `[Lachen]`, `[Klatschen]`
   * Entfernt bekannte Whisper-Halluzinationen (`Untertitel im Auftrag des ZDF`, `Amara.org`, `drillenzel`, `[indistinct]`, fremde Schriftsysteme wie Koreanisch/Japanisch/Chinesisch/Arabisch) restlos.
3. **Zeitspannen-Verschmelzung gegen Untertitel-Flackern (`aic_clean_and_normalize_segments()`)**:
   * Aufeinanderfolgende Segmente mit demselben Atmosphären-Tag (z. B. `[Stöhnen]` über mehrere Minuten hinweg, mit Pausen $\le 12$ Sekunden) werden zu **einem einzigen durchgehenden Zeitblock** (z. B. `[00:08 - 06:51] [Stöhnen]`) verschmolzen, statt im 2-Sekunden-Takt im Player aufzublinken.
   * Identische 1-Wort-Ausrufe (`Oh.`, `Ah.`, `Ja.`) innerhalb von 4,5 Sekunden werden dedupliziert.

---

## 7. 📍 Implementierte Dateien, Workflows & 5-Tab-Cockpit (`#/ai-compliance`, Stand: Phase 1–3 aktiv)

> **Server-Installations-Details:** Alle Linux-spezifischen Kompilierungsschritte (`whisper.cpp`, Modell-Pfade unter `/var/www/web1/priv/ai/`, Ollama-Systemd-Service & Gemma-4-Modelle) sind im Detail in `@ai-server-installation-guide.md` dokumentiert.

1. **Zentrale Kern-Bibliothek (`includes/ai_compliance_core.inc.php`)**:
   * [`includes/ai_compliance_core.inc.php`](file:///c:/xampp/htdocs/EroCloud/includes/ai_compliance_core.inc.php): Gemeinsame Funktionsbibliothek für das ACP-Cockpit (`#/ai-compliance`), die Film- und Fotoalben-Prüfung sowie den Hintergrund-Cronjob:
     * `aic_ensure_table()`: Erstellt und verwaltet automatisch die Datenbanktabelle `movies_ai_analysis`.
     * `aic_check_environment()`: Prüft den Live-Status von `FFmpeg`, `whisper.cpp` (`ggml-small-q5_1.bin` & `ggml-large-v3-turbo-q5_0.bin`) sowie `llama.cpp` (`127.0.0.1:8080`) / `Ollama` (`127.0.0.1:11434`) inkl. `open_basedir`-Fallback `aic_file_or_exec_exists()`.
     * `aic_get_allowed_whisper_languages()`, `aic_normalize_single_bracket_tag()` & `aic_clean_and_normalize_segments()`: Sprach-Whitelist, Halluzinations-Filter, Tag-Vereinheitlichung und Zeitblock-Verschmelzung.
     * `aic_process_single_movie_pipeline()`: Extrahiert temporär die 16kHz-Mono-WAV aus der bestehenden `.mp4`, führt `whisper-cli` mit `nice -n 15 -bs 1 -bo 1` (inkl. automatischem Sprach-Fallback) aus, bereinigt die Segmente, schreibt die `.vtt`-Untertiteldatei (`sub_{id}_{file_id}.vtt`) in den Filmordner, löscht die temporäre `.wav`-Datei sofort wieder und führt die BRAM-Textprüfung aus.
     * `aic_analyze_texts()`: Kombiniert Filmtitel, Beschreibung, SEO-Metadaten und das gesprochene Video-Transkript (nach HTML-/Entity-Bereinigung durch `aic_clean_html_text()`) und prüft sie gegen das deterministische BRAM-Regelwerk (`v1.3`). *(Hinweis: Für eine optionale Zuschaltung von Ollama `/api/chat` müsste im JSON-Payload von `aic_analyze_texts()` noch explizit `'model' => 'huihui_ai/gemma-4-abliterated:12b'` bzw. `:26b` ergänzt werden; aktuell läuft die Prüfung rein regelbasiert ohne LLM-Latenz.)*
     * `aic_render_bram_score_badge()`, `aic_render_movie_detail_bram_box()` & `aic_get_movie_bram_and_ai_tabs_data()`: UI-Renderer für Listen, Detail-Tabs („BRAM & KI-Analyse“ und „Audio & Transkript (.vtt)“) und Top-Compliance-Banner (sowohl im modernen ACP v2.0 als auch in den Legacy-ACP-Views).
     * `aic_build_content_rejection_prefill()` & `aic_format_violation_terms_for_partner()`: Erzeugt im ACP v2.0 (`MoviesCheckingController`, `PhotoAlbumsCheckingController`) automatisch einen passenden `reason_code` sowie eine höfliche, Website-Policy-sensitive Partner-Begründung in Du-Form für `#mc-reject-card` / `#pac-reject-card` (inkl. 1-Klick-Übernahme aus dem BRAM-Banner). Berücksichtigt dabei erkannte BRAM-/Cannabis-/Poppers-/KV-/NS-Treffer unter Einbeziehung von `ec_site_get_policy_by_domain()` sowie fehlende Darsteller, Zukunftsdaten (> 12 Monate), Stummfilme, Laufzeit < 3 Min., zu kurze Beschreibungen, abgelehnte Einzelfotos und abgelehnte 18+ ID-Shots (mit Standard-Du-Form-Fallback bei grünen Inhalten).
     * `aic_evaluate_movie_site_bram()`: Bewertet vorhandene `movies_ai_analysis`-Treffer dynamisch zur Laufzeit gegen die Pay4Coins-Zahlungsarten (`has_creditcard`, `has_paysafecard`) und Shop-Kategorien (`allow_poppers`, `allow_kv_ns`) der gewählten Ziel-Webseite (`visible_for_website`), ohne die Roh-Datenbanktabelle zu überschreiben. Gelb-Hinweise (`2.1`, `2.1b`), die wegen aktiver Kreditkarte/Paysafecard oder fehlender Pay4Coins-Shop-Kategorie auf der Ziel-Domain verboten sind, werden im ACP v2.0 (`#/movies-checking`, `#/movie-checking`, `#/movie-edit`) automatisch auf **Rot (`violation`, Score ≥ 90)** hochgestuft; zudem blendet das Top-BRAM-Banner (`#mc-bram-site-strip` inkl. Live-Umschaltung bei Domainwechsel via `App.syncMovieSiteBramBanner()`) die aktiven Zahlungsarten und den letzten Pay4Coins-Sync-Stand direkt sichtbar ein.
2. **BRAM-Regelwerk, Prompt & Batch-Konfiguration (`includes/ai_rules/`)**:
   * [`includes/ai_rules/bram_system_prompt.md`](file:///c:/xampp/htdocs/EroCloud/includes/ai_rules/bram_system_prompt.md): Vollständiger Markdown-System-Prompt für eine optionale LLM-Tiefenprüfung, unterteilt in **Kategorie 1: ROT (`violation` / Universeller Hard-Block)** und **Kategorie 2: GELB (`warning` / Nur auf Portalen ohne Kreditkartenabrechnung bzw. Paysafecard zulässig: KV, Scheiße, NS, Natursekt, Poppers, Cannabis/Kiffen/Joint, Hypnose + Grauzonen/Abwerbung)**.
   * [`includes/ai_rules/bram_keyword_rules.json`](file:///c:/xampp/htdocs/EroCloud/includes/ai_rules/bram_keyword_rules.json): Strukturierter DE/EN Keyword- & Wortstamm-Katalog (`v1.3.0`) inkl. `fetish_no_creditcard` (`2.1`) und `cannabis_no_creditcard` (`2.1b`, jeweils `warning`, Basis-Score 70).
   * [`includes/ai_rules/batch_config.json`](file:///c:/xampp/htdocs/EroCloud/includes/ai_rules/batch_config.json): Persistente Konfiguration für den Hintergrund-Cronjob (`cron_enabled`, `whisper_model_pref`, `whisper_threads`, `audio_limit_sec`, `order_direction`, `pause_on_ffmpeg_convert`, `max_movies_per_run`, `sync_empty_movie_lang`).
   * `includes/ai_rules/batch_status.json`: Laufzeit-Heartbeat des Workers (aktuell verarbeitete `movie_id`, letzte Meldung, Zeitstempel, Gesamtzähler).
   * `includes/ai_rules/ai_gateway_config.json` *(optionales Override-File)*: Überschreibt bei Bedarf die Default-Werte (`api_key`, `default_model`, `threads_normal`, `threads_busy`, `min_free_ram_mb`) aus [`api/ai_gateway.php`](file:///c:/xampp/htdocs/EroCloud/api/ai_gateway.php).
3. **Hintergrund-Cronjob (`cronjobs/ai_compliance_worker.php`)**:
   * [`cronjobs/ai_compliance_worker.php`](file:///c:/xampp/htdocs/EroCloud/cronjobs/ai_compliance_worker.php) (produktiv unter PHP `8.4.28`, siehe `@server-and-system-environment.md`):
     * Wird über LiveConfig / Crontab alle 2 Minuten aufgerufen (`*/2 * * * * /opt/php-8.4/bin/php /var/www/web1/htdocs/cronjobs/ai_compliance_worker.php >/dev/null 2>&1`).
     * Verhindert Überlappungen durch `flock()` auf `/var/www/web1/priv/tmp/erocloud_ai_worker.lock` (bzw. `TEMP_DIR/erocloud_ai_worker.lock`) und pausiert automatisch, sobald `convert_movie.php` aktiv Videos konvertiert (`convert_status = 1`).
4. **ACP v2.0 Routing & 5-Tab-Cockpit (`#/ai-compliance`)**:
   * **Modernes ACP v2.0 (produktiv auf `acp.erocloud.net`):** [`AiComplianceController.php`](file:///c:/xampp/htdocs/EroCloud/acp/acp_neu/app/src/Modules/AiCompliance/AiComplianceController.php) & [`views/index.php`](file:///c:/xampp/htdocs/EroCloud/acp/acp_neu/app/src/Modules/AiCompliance/views/index.php) unter der SPA-Route `#/ai-compliance` *(Legacy-Referenz im Archiv: [`acp/includes/ai_compliance.php`](file:///c:/xampp/htdocs/EroCloud/acp/includes/ai_compliance.php) & [`acp/includes/ajax/ai_compliance_action.php`](file:///c:/xampp/htdocs/EroCloud/acp/includes/ajax/ai_compliance_action.php))*:
     * **Tab 1 (Einzel-Video-Testlabor):** Auswahl eines Videos, Live-Whisper-Test mit wählbarem Audio-Umfang, editierbare Vorschau von Transkript & `.vtt`, detaillierter BRAM-Prüfbericht.
     * **Tab 2 (Batch- & Cronjob-Steuerung):** Fortschrittsbalken für alle >5.500 Videos, 15-Sekunden-Katalog-Schnellscan für alle Video-Titel/Beschreibungen in 250er-Paketen, Live-Browser-Batch mit 2-Sekunden-Status-Ticker und Server-Cronjob-Konfiguration.
     * **Tab 3 (Regelwerk & KI-Prompt):** Live-Editor für `bram_system_prompt.md` und `bram_keyword_rules.json`.
     * **Tab 4 (Analyse-Historie):** Schnellfilter nach BRAM-Ampel (`Rot`, `Gelb / Ohne KK`, `Grün`), Untertitel-Status (`.vtt vorhanden`, `Stummfilm`, `Offen`, `Fehler`) und Volltext-/ID-Suche.
     * **Tab 5 (`.vtt` Transkript-Inspektor):** Seitenweise Qualitätskontrolle aller erzeugten `.vtt`-Untertitel inkl. 1-Klick-Zwischenablage-Export, JSON-Download sowie dem Aktions-Button **„Alle bestehenden Transkripte & .vtt jetzt bereinigen + Fehlsprachen neu einreihen“** (`clean_and_requeue_all_transcripts`), der bestehende Datenbank-Segmente und `.vtt`-Dateien rückwirkend normalisiert, BRAM-Scores aktualisiert und Filme mit echten fremdsprachigen Halluzinationen automatisch für den Whisper-Cronjob zurücksetzt (`subtitle_status = 0`).

---

## 8. 🌍 Lokale KI-Übersetzungsmöglichkeiten (Audio & Text)

Für mehrsprachige Ausspielungen (Titel, Beschreibungen, SEO-Metadaten, Darsteller-Texte oder mehrsprachige `.vtt`-Untertitel) bietet die lokale KI-Infrastruktur auf dem EroCloud-Server zwei komplementäre Wege:

1. **Audio-zu-Englisch via `whisper.cpp` (bereits installiert)**:
   * `whisper-cli` unterstützt nativ den Parameter `--translate` (bzw. `-tr`), mit dem gesprochenes Audio aus jeder Ausgangssprache direkt in englische `.vtt`-Untertitel übersetzt werden kann.
   * **Einschränkung:** `whisper.cpp` ist ein reines Speech-to-Text-Modell (`Audio -> Text`). Es kann keine geschriebenen Datenbanktexte (wie Filmtitel oder Beschreibungen) übersetzen und beherrscht bei der direkten Audio-Übersetzung als Zielsprache ausschließlich Englisch.
2. **Beliebige Text- & `.vtt`-Übersetzungen via lokalem Ollama-Sprachmodell (`Gemma 4 26B / 12B Abliterated` auf `127.0.0.1:11434`)**:
   * Über den bereits laufenden lokalen Ollama-Dienst (`http://127.0.0.1:11434/api/chat`) stehen **`huihui_ai/gemma-4-abliterated:26b`** und **`huihui_ai/gemma-4-abliterated:12b`** direkt auf `t199` bereit.
   * **Vorteile für EroCloud:**
     * Übersetzt geschriebene **Filmtitel, Filmbeschreibungen, SEO-Tags sowie bestehende `.vtt`-Untertitel-Segmente** in beliebige Zielsprachen (`DE <-> EN, FR, ES, IT, NL, PL` usw.).
     * **Keine Zensur / Kein API-Block:** Im Gegensatz zu externen Cloud-Übersetzern (DeepL, Google, OpenAI) blockiert oder verfälscht das lokale Abliterated-Modell explizite Adult- und Fetisch-Begriffe nicht und verursacht keinerlei laufende API-Kosten pro Wort.

---

## 9. 🔗 Geschütztes EroCloud AI-Gateway (`api/ai_gateway.php` für Pay4Coins & interne Dienste)

Da der EroCloud Dedicated Server (`t199.nlserver.net` / `91.184.62.199`, Dell PowerEdge R720 mit **2× Intel Xeon E5-2690 v2 = 20 physische Kerne / 40 Threads** und **64 GiB DDR3 ECC RAM**) über erhebliche CPU- und RAM-Reserven verfügt, stellt EroCloud über [`api/ai_gateway.php`](file:///c:/xampp/htdocs/EroCloud/api/ai_gateway.php) (bzw. Clean-URL `https://api.erocloud.net/ai-gateway` via [`api/.htaccess`](file:///c:/xampp/htdocs/EroCloud/api/.htaccess)) ein geschütztes, hochverfügbares HTTPS-KI-Gateway für das **Pay4Coins Support-Ticket-System** sowie interne Dienste bereit:

1. **Installierte Gemma-4-Modelle & Systemd-/RAM-Isolierung auf `t199`**:
   * **Produktives Haupt-/Standardmodell (`default_model`):** **`huihui_ai/gemma-4-abliterated:26b`** (Familie `gemma4`, `25.8B` Parameter, Quantisierung `Q4_K_M`, `16,8 GB` Disk/RAM, dauerhaft warm im RAM über `keep_alive = 24h` – selbst mit geladenem `26b`-Modell bleiben auf `t199` rund **46,8 GB / ~73 % des 64-GB-Server-RAMs frei**).
   * **Installiertes schnelleres Zweit-/Fallback-Modell:** **`huihui_ai/gemma-4-abliterated:12b`** (Familie `gemma4`, `11.9B` Parameter, Quantisierung `Q4_K_M`, `7,0 GB` Disk/RAM).
   * **Intelligentes Single-Model-RAM-Management (`ec_ai_gateway_unload_other_models()`):** Vor einem Modellwechsel (z. B. `12b` $\leftrightarrow$ `26b`) wartet das Gateway laufende Berechnungen ab (`ec_ai_gateway_is_ollama_computing()`) und entlädt jedes andere aktuell im RAM liegende Modell gezielt per `keep_alive=0`, sodass niemals zwei große Modelle gleichzeitig RAM belegen (`OLLAMA_MAX_LOADED_MODELS=1`, `OLLAMA_NUM_PARALLEL=1`, `Nice=15`).
2. **Authentifizierung & Sicherheit**:
   * Zugriffe werden ausschließlich mit gültigem API-Key (`X-AI-Api-Key`, `Authorization: Bearer <key>` inkl. `REDIRECT_HTTP_AUTHORIZATION` für Apache `mod_fcgid` oder `api_key` im Body) per zeitkonstantem `hash_equals()` akzeptiert (`ec_ai_gateway_load_config()`, optional überschreibbar über `includes/ai_rules/ai_gateway_config.json`).
3. **Automatischer FFmpeg- & Whisper-Schutz (3-Stufen-Ampel in `ec_ai_gateway_get_server_state()`)**:
   * Vor jedem KI-Aufruf prüft das Gateway live auf `t199`:
     * **Aktive Video-Konvertierungen (`FFmpeg`)**: `SELECT COUNT(*) FROM movies WHERE convert_status = '1' AND status != 'deleted'` + `pgrep -c ffmpeg`.
     * **Aktive Untertitel-/BRAM-Cronjobs (`whisper.cpp`)**: Non-blocking Lock-Prüfung auf `TEMP_DIR/erocloud_ai_worker.lock` + `aic_get_worker_status()` (mit 300s Freshness-Check auf `batch_status.json`) + `pgrep -c whisper-cli` (**wichtig:** ohne `-f`, damit die `/bin/sh -c`-Subshell sich nicht selbst zählt!).
     * **RAM & Load Average**: `/proc/meminfo` (`MemAvailable`, mit `free -m`-Fallback bei aktivem `open_basedir`) + `sys_getloadavg()`.
   * **3-Stufen-Steuerung**:
     * 🟢 **GRÜN (`green` – Frei)**: Weder FFmpeg noch Whisper laufen $\rightarrow$ **Volle Power (`16 Threads` von `40`)**.
     * 🟡 **GELB (`yellow` – FFmpeg/Whisper aktiv oder Load $\ge 45\,\%$):** Automatische Drosselung im Standardmodus `busy_policy = 'throttle'` auf **6 Threads (Schon-Modus)**, sodass für Video-Streaming, FFmpeg und Whisper jederzeit **34 freie CPU-Threads** verbleiben (alternativ `busy_policy = 'pause'` $\rightarrow$ sofortige Rückgabe `busy: true`).
     * 🔴 **ROT (`red` – Freier RAM `< 2.500 MB` oder System-Load $\ge 85\,\%$ / `34.0`)**: Sofortige Schutz-Ablehnung (`busy: true`), damit der EroCloud-Server niemals überlastet wird.
4. **Unterstützte Gateway-Aktionen & Entkoppelter 3-Phasen-Async-Job-Runner**:
   * **`health` / `status` / `models`**: Liefert Live-Hardware-, RAM-, Swap-, CPU-Load- und Ampel-Telemetrie sowie über Ollama `/api/tags` und `/api/ps` alle installierten Modelle (`models_detailed`) inklusive der aktuell warm im RAM geladenen Modelle (`running_models`).
   * **`start_job` $\rightarrow$ `run_job` (bzw. CLI `--run-job=job_...`) $\rightarrow$ `check_job` (Empfohlener Async-Modus für `26b`)**:
     * `start_job` schließt sofort die MySQL-Verbindung (`p4c_close(DB_HOST)`), legt die Job-Parameter unter `TEMP_DIR/ec_ai_jobs/job_<hex>.json` (`0600`) ab, startet nach Möglichkeit direkt einen abgekoppelten PHP-`8.4`-CLI-Hintergrundprozess (`nohup /opt/php-8.4/bin/php ai_gateway.php --run-job=...`) und liefert die `job_id` in `< 0,1 Sek.` zurück (keine blockierten Web-Worker, kein `504 Gateway Timeout` bei längeren `26b`-Antworten).
     * Falls `exec` im Web-SAPI deaktiviert sein sollte, triggert der Client einmalig `run_job` (`ignore_user_abort(true)`).
     * Während der Berechnung serialisiert `erocloud_ai_gateway_chat.lock` parallele Anfragen sauber hintereinander, schreibt alle `1,5–2,0 Sek.` atomar den Live-Fortschritt (`phase`: `queued` $\rightarrow$ `waiting_queue` $\rightarrow$ `prefill` $\rightarrow$ `generating`, `content_chars`, `thinking_chars`, `elapsed_ms`, `threads_used`) und überwacht Ollama mit einem **55s-Queue-Watchdog**.
     * `check_job` liefert den Live-Fortschritt bzw. bei `done`/`error` das Endergebnis und **löscht die temporären Job-Dateien sofort nach Abholung** (verwaiste Jobs werden nach 30 Min. automatisch durch `ec_ai_gateway_cleanup_old_jobs()` entfernt).
   * **`chat` (Klassischer Synchron-Modus)**: Schließt ebenfalls vorab die DB-Verbindung (`p4c_close(DB_HOST)`) und sendet während des internen Ollama-Streamings alle 2 Sekunden ein Keep-Alive-Leerzeichen (`" "`), um Proxy-/Apache-Timeouts zu verhindern.
