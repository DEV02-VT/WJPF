# Plan: Event-Import von jigsawevent nach WJPF

Stand: 2026-12-01. Status: Code umgesetzt, Deployment offen.

| Teil | Stand |
|---|---|
| A: Feed in jigsawevent | umgesetzt, Commit `4c56dbd` auf `feature/event-feed` |
| B: Import, Cron, Kalender, Admin | umgesetzt, Commits `a86baf0` und `842e3f2` auf `feature/jigsawevent-import` |
| Save-the-Date-Popup (Abschnitt 7) | umgesetzt, Commit `0fc4e62` auf `feature/jigsawevent-import` |
| Deployment | offen, siehe „Reihenfolge“ |

Die Abschnitte „Ausgangslage“ und „Teil A“/„Teil B“ beschreiben Planung und Stand vor der Umsetzung.

## Ziel

WJPF holt regelmäßig die veröffentlichten Events aus jigsawevent ab und speichert
sie in der eigenen Datenbank. jigsawevent stellt dafür eine API bereit.

## Ausgangslage

**jigsawevent hat bereits eine API** (`api/index.php`, `X-API-Key`). Für diesen Zweck passt sie nicht:

- **Nur eigene Events:** `/events` und `/events/upcoming` liefern nur Events des Vereins, dem der Key gehört. `documents/api.md` verspricht dagegen „alle Vereine“ und nennt den nicht vorhandenen Pfad `/upcoming_events`.
- **Zu viele Rechte:** Ein Vereins-Key darf auch `PUT /members`. Ein reiner Lesezugriff sollte das nicht können.
- **Unveröffentlichtes enthalten:** `/events` filtert laut Doku-Beispiel (`status: 1`) offenbar nicht nach Status (`get_association_events()` noch prüfen).
- **Versteckte Events:** `GLB_EVENT_MODE_PRIVATE_HIDDEN` wird im PHP-Code nur definiert, aber über die Konstante nirgends gefiltert. `get_upcoming_events()` filtert den Modus nicht.

**In WJPF** ist `appointment` das passende Ziel: Kalender, Karte und Admin-Tabelle nutzen es bereits. Es fehlen Fremd-ID, Sync-Status und Cron-Infrastruktur. `init.php` lädt `functions_appointment.php` nicht, der Cron muss es selbst einbinden.

## Architektur

```
Cron (stündlich) → wjpf/cron/sync_jigsawevent.php
   → GET jigsawevent/api/v1/feed/events  (nur lesend, eigener Key)
   → validieren → Upsert in appointment → Entfallenes ausblenden
```

Abgerufen wird jedes Mal der vollständige Bestand kommender Events. Das erkennt
auch Löschungen und braucht kein `updated_at`, das `event` nicht hat.

## Teil A: jigsawevent

| Datei | Änderung |
|---|---|
| `api/index.php` | Route `feed/events` vor `api_authenticate()` einhängen, bestehende Routen unverändert |
| `api/includes/api_auth.php` | `api_authenticate_feed()`: SHA-256-Hash per `hash_equals` gegen die Liste `Config::FEED_API_KEY_HASHES` (Name => Hash, ein Schlüssel je Abholer), leer = gesperrt |
| `api/includes/v1/feed.php` (neu) | Handler und schlankes Ausgabeformat |
| `includes/functions_event.php` | `get_feed_events()` |
| `documents/api.md` | Feed dokumentieren, falsche `/upcoming_events`-Angaben korrigieren |

**Filter:** Status in (3 veröffentlicht, 4 abgeschlossen, 5 abgesagt, 6 Save the date), kein Testevent, Modus ≠ 3, Ende (oder Beginn bei `0000-00-00`) ≥ heute.

**Antwort:**

```json
{
  "data": {
    "generated_at": "2026-11-30T10:00:00+01:00",
    "count": 1,
    "events": [{
      "id": 2, "title": "…", "status": 3, "save_the_date": false,
      "begin": "2027-03-05", "end": null, "level": 3,
      "organizer": "…", "url": "https://…/event.php?id=2", "online": false,
      "location": {
        "name": "…", "street": "…", "house_number": "…", "zip": "…",
        "town": "…", "country_code": "DE", "latitude": "…", "longitude": "…"
      }
    }]
  }
}
```

Titel auf Englisch, sonst in der Eingabesprache des Vereins. Bei Save the date ist
die Detailseite gesperrt, daher `url` = externer Link oder leer. Bei Online-Events
ist `location` `null`. Personen-, Zahlungs- und Anmeldedaten gehören nicht in den Feed.

## Teil B: WJPF

### 1. Datenbank (`database/tables.sql` und `database/update.sql`)

```sql
ALTER TABLE appointment
  ADD COLUMN source varchar(20) NOT NULL DEFAULT 'manual',
  ADD COLUMN external_id int NULL,
  ADD COLUMN sync_status tinyint NOT NULL DEFAULT 1, -- 1 aktiv, 2 abgesagt, 3 entfallen
  ADD COLUMN hidden tinyint(1) NOT NULL DEFAULT 0,   -- vom Admin ausgeblendet
  ADD COLUMN synced_at DATETIME NULL,
  ADD UNIQUE KEY uq_appointment_source (source, external_id);
```

Für das Save-the-Date-Popup kommt eine zweite Migration dazu:

```sql
ALTER TABLE appointment
  ADD COLUMN save_the_date tinyint(1) NOT NULL DEFAULT 0,
  ADD COLUMN organizer varchar(255) NOT NULL DEFAULT '';
```

Manuelle Termine bleiben unberührt (`external_id` NULL ist im Unique-Key mehrfach erlaubt).

### 2. Konfiguration

`includes/settings/config.php` (gitignored): `JIGSAWEVENT_API_URL`, `JIGSAWEVENT_API_KEY`, `CRON_SECRET`.

### 3. `includes/functions_jigsawevent.php` (neu)

- `fetch_jigsawevent_events()`: vorhandener Symfony HttpClient, Timeout, TLS-Prüfung, keine Redirects
- `map_jigsawevent_event()`: Pflichtfelder, Datum, Länge, Ländercode, Koordinaten, nur `http(s)`-Links, `decode()`
- `upsert_jigsawevent_appointment()`: eigenes SQL, da `create_appointment()` ohne Verband `''` in die FK-Spalte schreibt; `association_id` und `author_id` bleiben NULL
- `sync_jigsawevent()`: Ablauf, Transaktion, Statistik

### 4. `cron/sync_jigsawevent.php` (neu)

Aufruf auf dem Live-Server ausschließlich per URL, stündlich:
`https://<wjpf-host>/cron/sync_jigsawevent.php?key=<CRON_SECRET>`

- `chdir` ins Projekt, dann Zugriffsprüfung wie `require_cron_access()` in jigsawevent: `hash_equals`, leeres Secret = gesperrt (403). CLI bleibt für lokale Tests erlaubt.
- Secret: mindestens 32 zufällige Bytes als Hex, eigenes Secret nur für diesen Cron. Es steht in der URL und damit in Server-Logs, nicht selbst loggen.
- Erfolg am HTTP-Status erkennbar: 200 ok, 403 falscher Key, 409 Lauf aktiv, 500 Fehler. Ausgabe als Text ohne SQL-Meldungen, Pfade oder Keys, `Cache-Control: no-store`.
- Laufzeit: API-Timeout 20 s gesamt, `ignore_user_abort(true)`, damit ein Verbindungsabbruch des Aufrufers den Lauf nicht abschneidet.
- `GET_LOCK` gegen Parallelläufe, alle Änderungen in einer Transaktion (Abbruch = keine Teilstände).
- Trockenlauf per `&dry_run=1` (CLI: `--dry-run`), mit demselben Key.
- Log über `log_info`/`log_error`.

### 5. Schutzregeln

- HTTP-Fehler, ungültiges JSON oder `count` ≠ Anzahl: Abbruch ohne Änderung.
- Als entfallen gelten nur noch nicht beendete Importe, die im Feed fehlen. Ihre Zeilen werden markiert, nie gelöscht. Taucht das Event wieder auf, wird es reaktiviert.
- Liefert der Feed 0 Events oder würden über 50 % (und mehr als 5) entfallen: nichts markieren, Fehler loggen.
- Ein ungültiges Event wird übersprungen, gilt aber nicht als entfallen.

### 6. Anzeige und Admin

- `get_appointments()`: nur aktiv und nicht ausgeblendet. Es filtert derzeit `begin >= heute`, laufende mehrtägige Events fehlen also; das mit korrigieren.
- Termine ohne Link nicht als leeren `<a href="">` ausgeben.
- `get_appointment_coordinates()` auf `json_encode` mit `JSON_HEX_TAG` umstellen. Titel und Links landen dort roh in JavaScript, mit Fremddaten ein XSS-Risiko.
- `admin_appointment.php` und `datatable/get_appointment.php`: Quelle anzeigen, bei Importen statt Bearbeiten/Löschen nur Aus-/Einblenden. Sonst überschreibt der nächste Lauf die Änderung oder legt den Termin neu an.
- `set/set_appointment.php`: dieselbe Sperre serverseitig, plus Aktion „Hide“.
- 4-Byte-Zeichen (Emojis) beim Import entfernen, da WJPF `utf8` statt `utf8mb4` nutzt.

### 7. Save the date

- Der Import übernimmt `save_the_date` und `organizer` aus dem Feed.
- Im Kalender und auf der Karte öffnet ein Save-the-Date-Termin ein Popup mit Datum, Ort, Veranstalter und Hinweistext (`includes/dialog_save_the_date.php`, `js/save_the_date.js`, Daten aus `render_save_the_date_data()`). Leere Zeilen werden ausgeblendet.
- Das Popup enthält bewusst keinen Link, auch wenn das Event einen externen Link hat.
- Save the date kommt nur aus dem Import, eine Admin-Eingabe für manuelle Termine gibt es nicht.
- Der Kalender verträgt fehlende Spalten, der Import nicht: Die Migration muss vor dem Code laufen.

## Reihenfolge

1. Feed in jigsawevent bauen, per `curl` testen
2. DB-Migration in WJPF
3. Import und Cron, erst als Trockenlauf (`dry_run=1`)
4. Kalender und Admin
5. Deployment (offen): **jigsawevent zuerst**, dann WJPF-DB (beide Migrationen), WJPF-Code, Dry-Run, Import, Cron aktivieren

## Tests

Geplante Testfälle. Am 2026-12-01 wurde nur das Popup geprüft (Headless-Chrome, lokal, 1280 und 500 px):
Kalender, Karte und leere Ortszeile in Ordnung, keine JavaScript-Fehler.

- **API:** ohne/mit falschem Key → 401; Vereins-Key am Feed → 401; Feed-Key an `/members` → 401; Testevent, versteckt und in Planung fehlen
- **Import:** zweiter Lauf erzeugt keine Dubletten; Änderung, Absage, Entfall, Rückkehr; manuelle Termine unverändert
- **Fehler:** Timeout, 500, defektes JSON, leerer Feed → Datenbestand unverändert
- **Cron:** ohne/mit falschem Key → 403; leeres Secret → 403; paralleler Aufruf → 409; API-Fehler → 500; `dry_run=1` schreibt nichts
- **Sicherheit:** Titel mit `"`, `</script>`, Backslash; Link `javascript:`

## Entscheidungen (2026-11-30)

1. **Umfang:** Alle Level werden importiert, kein Level-Filter.
2. **„Privat angezeigt“ (Modus 2):** wird übernommen. Versteckte Events (Modus 3) nie.
3. **Save the date:** wird übernommen und als Popup ohne Link-Button angezeigt (2026-12-01).
4. **Abgesagte Events:** werden ausgeblendet (`sync_status = 2`, Zeile bleibt erhalten).
5. **Intervall:** stündlich.
6. **Cron:** auf dem Live-Hosting nur per URL.

## Hinweis zu Dubletten

Doppelte Einträge mit bereits manuell gepflegten Terminen erkennt der Import nicht
automatisch; der Dry-Run soll Verdachtsfälle (gleiches Datum und Land) auflisten.
