# Historischer Vertrag für Kienzlefon 3.0 und Middleware 1.6.2

**Dieser Vertrag gilt ausschließlich für Altversionen.** Für den aktuellen Quellstand gelten die [persönliche Telefonwahl](TELEFONIE-3.2-APP.md) und die [Umstellungsanleitung](INSTALLATION.md#freie-telefonwahl-mit-kienzlefon-32). Die unten beschriebenen alten Schlüssel und Telefonzuordnungen werden nicht mehr verwendet.

Dieser Vertrag beschreibt die Middleware 1.6.2 mit Control v2. Die HTTP-Pfade der Middleware bleiben unter `/api/v1`. Die Versionsnummer 2 bezeichnet die Gesprächssteuerung zwischen Middleware und Kienzlefon.

## Zuständigkeiten und Einrichtung

1. Im Fon-Webadmin die Nebenstelle **300 Hausbesuch** als externes Telefon anlegen. Mobilziel und freigegebene Praxis-Absenderrufnummer ausschließlich dort hinterlegen. Unter „Eigene Arbeitsplätze“ die stabile Kennung `laptop` eintragen. Im Beispiel heißt die Anlage `praxis`.
2. Im App-Backend die angemeldete Sitzung fest an den Arbeitsplatz binden, beispielsweise mit dem serverseitig bestimmten `KIENZLEFON_WORKPLACE_ID`. Das editierbare Telefonfeld, URL-Parameter, Browser-Header und frei gewählte JSON-Felder sind kein Identitätsnachweis. Der App-Proxy überschreibt diese Angaben mit der authentifizierten Arbeitsplatzkennung und der konfigurierten Anlagenkennung. Beim Wechsel der Sitzung die bisherigen Gespräche und ausstehenden Anzeigen verwerfen.
3. In der Middleware muss `clients.laptop.extension` den String `"300"` enthalten. Die Erweiterung braucht einen aktiven Eintrag in `telephony.extensions`. Die Beschriftung des Telefons kommt aus Fon. Auch andere aktive Arbeitsplätze müssen im Fon-Verzeichnis und im neuen Dienstzugang freigegeben sein. Die vorhandenen App-Beschränkungen `workplace_mode` und `allowed_clients` gelten zusätzlich.
4. Ab Fon 3.0.2 auf demselben Server die [automatische Kopplung](INSTALLATION.md#automatische-kopplung-mit-kienzlefon) verwenden. Der Einzelzugang entfällt. Ohne freigegebene Arbeitsplätze bleibt die Übersicht erreichbar.

### Manueller Zugang für getrennte Server oder Fon 3.0 bis 3.0.1

An der Basis einen eigenen Gesprächszugang registrieren. Die folgenden Befehle sind ein Beispiel für die Ersteinrichtung auf demselben Linux-Server. Das Ziel der Registrierung muss neu sein. Bei mehreren Arbeitsplätzen alle gewünschten IDs im selben Aufruf mit jeweils einem `--client` angeben. Eine erneute Registrierung unter derselben Dienstkennung dreht den Schlüssel.

```bash
sudo install -d -m 0700 /etc/kienzlefon-t2med
sudo /opt/kienzlefon/venv/bin/kienzlefon-control-setup register --calls \
  --id t2med-phone --client laptop --token-file /etc/kienzlefon-t2med/calls.token
```

Den ersten Befehl nur bei fehlendem Konfigurationsverzeichnis verwenden. Der Installer übernimmt bei der Fon-Übergabe mit `[call_control]` den vorbereiteten Schlüssel für den Dienstbenutzer `kienzlefon-t2med` mit Modus 0600. Er vergleicht Anlagenkennung und Control-Version. Bei bereits installiertem Dienst kann der Administrator den Schlüssel mit diesen Rechten selbst bereitstellen und die Konfiguration ergänzen. Für getrennte Server einen geschützten Übertragungsweg und eine private, verschlüsselte Verbindung verwenden. Dienstschlüssel gehören weder in den Webroot noch ins Repository.

### Middleware-Konfiguration

Die Werte in die schon vorhandenen Tabellen von `/etc/kienzlefon-t2med/config.toml` einfügen. Bestehende Datei- und Schlüsselpfade für Control v1, App, Statistik und Rufgruppen beibehalten.

```toml
[telephony.extensions]
"300" = "Hausbesuch"

[clients.laptop]
label = "Hausbesuch"
extension = "300"
directory = "laptop"

[telephony_control]
enabled = true
base_url = "http://127.0.0.1:8767"
pbx_id = "praxis"
calls_token_file = "/etc/kienzlefon-t2med/calls.token"
calls_web_bindings = []
```

Die Praxis-App benötigt keine feste IP für den Laptop. Für das **separate Middleware-Webfenster** kann ein Administrator in einem vertrauenswürdigen Netz eine feste, eindeutig zugeordnete Quell-IP freigeben, etwa `calls_web_bindings = ["laptop=192.0.2.42"]`. Die Prüfung verwendet die unmittelbare TCP-Gegenstelle. Gemeinsame Proxy-, NAT- und wechselnde Adressen eignen sich dafür nicht. Ohne Zuordnung gibt dieses Fenster keine Gespräche oder Telefonaktionen frei. Für den GDT-Aktenaufruf das zum Arbeitsplatz gehörende Verzeichnis und dessen Rechte wie bisher einrichten.

Beim ersten Wechsel einer bestehenden Installation die Arbeitsplätze prüfen und ggf. über `--reconfigure` ergänzen. Die Fon-Übergabe erfolgt über `--ami-connection-file`, lokal einschließlich Zählern und App-Kopplung über `--with-app-telephony`. Bei einem Export mit Control v2 müssen ein passender Control-Zugang und der Gesprächsschlüssel vorliegen. Die separate Prüfung ruft nur Zustände ab.

```bash
sudo -u kienzlefon-t2med php /opt/kienzlefon-t2med/bin/check-telephony-control.php
```

Außerhalb der automatischen lokalen Kopplung gilt die manuelle Einstellung. Ein leerer `calls_token_file` erhält den bisherigen AMI-Betrieb für Anlagen ohne externe Telefone. Mit gesetztem Pfad verwendet die gesamte Middleware für Gespräche Control v2. AMI liefert dann nur die Statistik. Bei fehlender Verbindung gibt es keinen automatischen AMI-Wahlversuch, keine Kanalsuche und keine Namensrückgabe über AMI. Die neue App muss vor Aktivierung der externen Telefone die Arbeitsplatzbindung unterstützen.

## Vertrag zwischen App-Proxy und Middleware

Alle nachfolgenden Routen sind **POST** unter `/api/v1/practice/`. Der App-Proxy prüft Anmeldung, Origin und CSRF. Er setzt `Content-Type: application/json` sowie `Authorization: Bearer <Arbeitsplatzschlüssel>` aus der vorhandenen Datei `/etc/kienzlefon-app/t2med-token.workplace`. Dieser Schlüssel bleibt im PHP-Proxy. Der getrennte Gesprächsschlüssel der Basis bleibt auf dem Middleware-Server.

### Version erkennen

`POST /api/v1/practice/capabilities` mit `{"abfrage":"telefonie"}` benötigt nur den Arbeitsplatzschlüssel. Für die automatische Kopplung ab Middleware 1.6.2 sendet der Proxy bei einer vertrauenswürdigen Bindung bereits zur Abfrage die beiden unten genannten Header. Ohne Bindung lässt er beide weg. Eine erfolgreiche Antwort ohne eigenes Telefon sieht so aus.

```json
{"call_control_version":2,"directory_available":true,"workplace_bound":false,"desk_available":false,"reason_code":"workplace_unassigned"}
```

Die Übersicht separat über `GET /api/v1/telephony/overview` mit dem Basiszugang des App-Servers abrufen. Dafür ist kein Arbeitsplatz erforderlich. `directory_available=false` bedeutet, dass es keine aktuellen Statusdaten gibt. Veraltete Anzeigen als unbekannt darstellen. Für Aktionen müssen `workplace_bound` und `desk_available` wahr sein. Zusätzlich gelten die Rechte des jeweiligen Gesprächs. Die Gründe lauten `directory_unavailable`, `workplace_unassigned`, `workplace_forbidden` oder `desk_unavailable`. Bei bestätigter Verfügbarkeit ist `reason_code` null. Eine gesperrte Bindung verhindert auch den Zugriff über eine frei angegebene Client-ID.

Bei der bisherigen manuellen Anbindung bleibt die Antwort `{"call_control_version":2}` für v2 oder `{"call_control_version":1}` für den AMI-Betrieb. Ältere Middleware kann auf diese Probe HTTP 404 oder `unknown_client` liefern. Bei einer gestörten oder abgelehnten v2-Anfrage keine alternative Wahl auslösen. Die Probe im Backend durchführen.

Für alle folgenden Arbeitsplatzaufrufe einschließlich `patient` setzt der App-Proxy im v2-Betrieb zusätzlich zwei Header.

```http
X-Kienzlefon-Workplace: laptop
X-Kienzlefon-Pbx-Id: praxis
```

Die Middleware prüft den Body gegen die Header. Sie ermittelt die Nebenstelle aus der bestätigten Zuordnung und prüft das zugehörige `own_phone` der Anlage. An die App gehen ausschließlich die logische Nebenstelle, freigegebene Rufziele, der öffentliche Gesprächspartner, Gesprächskennungen, Status und Bedienrechte. Zugangsdaten, Providerkanäle und das hinterlegte Mobilziel bleiben außerhalb der App.

### Aufrufe

| Route | JSON-Beispiel |
|---|---|
| `desk` | `{"client_id":"laptop"}` |
| `dial` extern | `{"client_id":"laptop","request_id":"19eaf4fb-d03b-42da-bb52-d33575c82e6c","target_type":"external","target":"0305550100"}` |
| `dial` intern, von einem anderen Arbeitsplatz | `{"client_id":"desk","request_id":"5967cc5f-08e1-46b4-9c58-7167337b0312","target_type":"internal","target":"300"}` |
| `transfer` mit Rücksprache | `{"client_id":"laptop","request_id":"c50325f9-a521-4d4a-9b76-7e2c32d6cb1c","call_id":"f10ef45b-3efe-565a-906b-c41cdb78a6e2","mode":"attended","target_type":"internal","target":"201"}` |
| `transfer` direkt zur 300 | `{"client_id":"desk","request_id":"a17cf0c8-aee7-401e-9b36-f329721c0be0","call_id":"6202795c-19db-5757-9e83-0b2643b68bdf","mode":"blind","target_type":"internal","target":"300"}` |
| `complete` | `{"client_id":"laptop","transfer_id":"eaa160c8-f144-4253-83d0-295b5b3cc456","request_id":"b7d20286-2b18-495a-b79f-86870afb52f2"}` |
| `cancel` alternativ | `{"client_id":"laptop","transfer_id":"eaa160c8-f144-4253-83d0-295b5b3cc456","request_id":"0981a38b-9037-4e4f-91f7-a8ed47b08810"}` |
| `request` nach unklarer Antwort | `{"client_id":"laptop","request_id":"19eaf4fb-d03b-42da-bb52-d33575c82e6c"}` |
| `patient` nach bewusster Auswahl | `{"client_id":"laptop","number":"0305550100","patient_number":123,"request_id":"6cadac57-565c-44d0-98ce-488c51be162f"}` |

In den Beispielen mit `"client_id":"desk"` sendet der Proxy den Header `X-Kienzlefon-Workplace: desk`. Nummern bleiben Strings. Für `dial` akzeptiert die Middleware auch das bisherige Feld `number` und erkennt interne Ziele am aktuellen Verzeichnis. Die App sollte stets den Zieltyp angeben. Die Middleware ergänzt `source_extension` und `pbx_id`. Für `complete` und `cancel` gehört die **transfer_id** der Rücksprache in den Body. Für jede neue bewusste Aktion eine neue kleingeschriebene UUIDv4 als `request_id` erzeugen. Gesprächs- und Abschnittskennungen unverändert als undurchsichtige Strings verwenden, auch UUIDv5.

### Antworten und Anzeige

Der App-Proxy erhält bei Erfolg HTTP 200. Die Auftragsantwort ist ein flaches Objekt. Die interne Fon-Antwort HTTP 202 mit `request` wird von der Middleware ausgewertet. Ein gekürztes Beispiel für die App folgt.

```json
{
  "request_id": "19eaf4fb-d03b-42da-bb52-d33575c82e6c",
  "client_id": "laptop",
  "extension": "300",
  "state": "accepted",
  "phase": "requested",
  "call_id": "7ca0e5a0-fe29-4344-aaec-d10c686e24fe",
  "transfer_id": null,
  "reason": null
}
```

`accepted` bestätigt den Auftrag. Auch bei HTTP 200 sind `failed` und `unknown` möglich. Bei Zeitüberschreitung die ursprüngliche ID behalten und über `request` und `desk` abgleichen. `request` liefert die gespeicherte Quittung mit `state` und IDs. Keine automatische neue Wahl, auch bei `request_not_found`. Ein unverändert wiederholter Auftrag mit derselben ID wird lokal abgeglichen. Ein anderer Inhalt mit derselben ID führt zu HTTP 409.

`desk` etwa alle zwei Sekunden ohne überlappende Aufrufe laden. Nach einer Aktion sofort aktualisieren. Bei ausgebliebener Aktualisierung spätestens nach zehn Sekunden Aktionen sperren und den Status als unbekannt kennzeichnen. Bei `available=false`, Anmelde- oder Verbindungsfehlern sofort sperren. Nach Wiederverbindung einen neuen Stand abwarten.

| Feld im Ergebnis von `desk` | Verwendung |
|---|---|
| `call_control_version`, `available`, `client_id`, `extension`, `label` | Eigenes Telefon als „300 Hausbesuch“ anzeigen. |
| `extensions[]` | `id`, `label`, `state`, `own_phone`, `click_to_dial_source`, `dial`, `transfer_target`. Nur bei eigener wählbereiter Nebenstelle im Zustand `idle` wählen. `dialing`, `ringing`, `busy`, `unknown` getrennt darstellen. `idle` sagt nichts über Mobilfunkempfang aus. |
| `calls[]` | `id` entspricht `call_id`. `leg_id` bezeichnet den eigenen aktiven Abschnitt. Dazu kommen `group`, `phase`, `state`, `reason`, `number` bzw. `peer_number`, `name`, `name_status`, `treffer`, `legs`, `transfer`, `allowed_actions`, `can_transfer`. Ein leerer Gesprächspartner kann eine unterdrückte Nummer sein. |
| `legs[]` je Gespräch | `leg_id`, `extension`, `role`, `phase`, `reason`. Bei `employee` die eigene Nebenstelle vergleichen. Für die Gegenseite gibt es `peer`, für das Rückfrageziel `consult_target`. Interne Ziele können selbst Mitarbeiter sein. |
| `treffer[]` je Gespräch | `patientennummer`, `vorname`, `nachname`, `name`, `geburtsdatum`. Patientensuche verwendet nur die freigegebene Gegenstelle. Die App zeigt bei mehreren Treffern eine Auswahl. |
| `outgoing[]` | Anzeige anhand von `request_id`, `call_id`, `number`, `phase` und `reason`. Nicht doppelt als Anruf zählen, wenn dieselbe `call_id` in `calls` vorkommt. |
| `transfers[]` | `request_id`, `transfer_id`, `call_id`, `source_extension`, `mode`, `target_type`, `target`, `phase`, `allowed_actions`, `can_complete`, `can_cancel`. Abgeschlossene Anzeigen können noch kurz sichtbar sein. Immer über die ID zuordnen. |
| `requests[]` | Quittungen bei der Abstimmung offener Aufträge. |
| `events[]`, `pbx_epoch`, `event_seq` | Ergänzende Ereignisse, keine vollständige Browser-Historie. Die Middleware führt den Cursor je Arbeitsplatz. Bei jeder Antwort gilt der aktuelle Stand in `calls` und `transfers`. Nach einem Epochenwechsel lokale Zuordnungen neu aufbauen. |

### Gesprächsphasen

- `dialing_employee` bedeutet, dass die eigene Nebenstelle angewählt wird. Nur `ringing_extension` bestätigt ein Klingelsignal. `employee_answered` bedeutet Netzannahme. Die Mobilbox muss abgeschaltet sein. Fon wählt sofort weiter, ohne Ansage, Taste oder zweiten App-Auftrag.
- `dialing_target`, `ringing_target`, `target_answered` und `connected` unterscheiden Wahl, Klingelsignal, Zielannahme und bestätigte Brücke. Schnelle Übergänge können zwischen zwei Abrufen liegen. Auf beiden externen Abschnitten die Praxisrufnummer prüfen.
- Bei eingehenden Angeboten `calls[].state` und den eigenen Abschnitt auswerten. Ein `leg_ended` mit `answered_elsewhere` entfernt nur dieses Angebot. Das betreffende Gespräch kann an einer anderen Nebenstelle weiterlaufen. `group` ist `normal`, `specialist` für ROT oder `null`.
- Nur die bestätigten `allowed_actions` anbieten. `blind` übergibt direkt. `transferred` bestätigt die Übergabe, `target_connected` die tatsächliche Zielverbindung. Bei Misserfolg nach bis zu 30 Sekunden folgen `returning` für bis zu 20 Sekunden und ggf. `priority_queue`. Die Basis steuert den Rückfall.
- `attended` startet die Rücksprache. Auf `consult_requested` bzw. `requested` folgen `dialing_target` und bei Brücke `consulting`. Nur der ursprüngliche Arbeitsplatz darf abschließen oder abbrechen. Bei `completing` bzw. `cancelling` auf `target_connected` bzw. `returned` warten. Aus der Auftragsannahme keinen Erfolg ableiten.
- `ended`, `failed`, `unknown` und `unconfirmed` berücksichtigen. Mögliche Gründe sind `busy`, `rejected`, `no_answer`, `no_capacity`, `unavailable`, `answered_elsewhere`, `normal`, `state_lost`, `unknown` oder `null`. Ohne Annahme der 300 darf die Zweitwahl nicht beginnen.

### Fehler, Gruppen und Zähler

Fehler haben die Form `{"error":{"code":"call_conflict","message":"…","retryable":false}}` mit ggf. weiteren Feldern. HTTP 400 umfasst ungültige Anfragen oder Ziele, 401/403 eine fehlende Berechtigung, 404 eine unbekannte ID, 409 insbesondere `extension_busy`, `request_id_conflict` und `call_conflict`. Bei 503/504 den Dienstzustand neu laden. Keine automatischen Schreibwiederholungen.

Die [Nebenstellenübersicht, Gruppenrechte und Zähler](TELEFONIE-STEUERUNG.md) behalten Control v1 und den bisherigen separaten Zugang. Die unveränderte v1-Übersicht kann für den neuen Zwischenzustand `dialing` den Wert `unknown` zeigen. Die App verwendet für den präzisen Telefonzustand `desk`. Für Normal und ROT weiter Richtungsrechte, Revision, Ablaufzeit und Schutz des letzten Teilnehmers beachten. Eingangsziele und die priorisierte Warteschlange bleiben Anlagenfunktionen.

## Nachweis und gemeinsame Abnahme

`tests/integration/test_calls_v2.py` verwendet den echten Fon-HTTP-Dienst mit simulierter Anlage und temporären Daten. `KIENZLEFON_SOURCE` kann auf den entpackten Ordner `kienzlefon` zeigen. Die HTTP-Anfragen bleiben auf Loopback. Die Middleware verwendet für eingehende UUIDv5-Gespräche den aktuellen `state`, da der Einzelabruf `calls/<id>` im vorliegenden Fon-Paket nur UUIDv4 akzeptiert.

Am Testsystem gemeinsam prüfen, dass 300 am Laptop richtig erscheint, der Provider auf beiden Abschnitten die Praxisnummer zeigt, Abweisung und Nichtannahme die Zweitwahl verhindern und ein belegtes Handy kein zweites Angebot erhält. Normal und ROT mit beiden Annahmereihenfolgen, ursprüngliche Rufnummer und Aktentreffer, direkte und betreute Vermittlung von und zur 300, Abbruch, Abschluss, Rückfall, Wartemusik und Wiederverbindung testen. Zwei externe Sprachkanäle für Handy und externes Ziel sowie den möglichen dritten Kanal bei externer Rücksprache berücksichtigen. Eine fehlende Leitung darf kein bestehendes Gespräch unterbrechen.
