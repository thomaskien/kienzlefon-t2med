# Architektur und Schnittstellen

Ein PHP-CLI-Prozess unter systemd liefert Weboberfläche und API. Die App-Telefonie läuft über einen einzigen Control-v2-Dienstzugang zu Kienzlefon ab 3.2. Der eigenständige AMI-Monitor arbeitet unabhängig davon.

Mit Fon 3.2 und Middleware ab 1.8.1 bestätigt `UnifiedControl` die Telefonrechte über `phone_access` und prüft das Verzeichnis je Revision und Laufzeit. `PhoneSelection` speichert pro Anlage, Installation und pseudonymem Benutzer die Nummer, Instanz, Sitzung und den Hash des Auswahlwerts in der geschützten SQLite-Datenbank. `CallDesk` trennt Ereignisse und offene Aufträge nach dieser Sitzung. Ein Wechsel verwirft den bisherigen Zugriff. Verbindungen zu Fon verwenden die Sitzungs- und Instanzheader sowie bei Aufträgen die aktuelle Revision. Die [App-Schnittstelle](TELEFONIE-3.2-APP.md) verwendet im Modus `selected_extension` die bestätigte Telefonwahl als GDT-Ziel. Rufgruppen bleiben unabhängig davon.

Die Middleware prüft die Anlagen- und Installationskennung über `GET /control/v2/connection`. Die persönlichen Telefone stammen nur aus dem aktuellen Fon-Verzeichnis. Für Telefonaktionen gelten ausschließlich die effektiven Rechte unter `phone_access.permissions` im Modus `directory`. Bei fehlender Freigabe, ungültiger Instanz oder unerreichbarer Anlage bleiben Aktionen gesperrt. `TelephonyControl` liest die Live-Zähler unter `/control/v2/plant/`. `InstallationRouting` prüft die installationsweiten Rechte separat über `/control/v2/routing/access`. `/control/v2/statistics` liefert den vollständigen Tagesstand. `/control/v2/occupancy` dient der Belegungsprüfung. Alle Aufrufe verwenden dasselbe Ziel, dieselbe Quelladresse und denselben Dienstzugang. Die Praxis-App spricht nur mit der Middleware.

Standardquelle ist ein persistenter SQLite-Patientenbestand; die Go-Binary `libexec/fhir-importer` erneuert ihn nach einem T2med-Aufruf atomar. APS-Abfragen laufen nur im ausdrücklich konfigurierten Altbetrieb. Die Middleware hält den Anrufzustand und den Lookup-Cache im Arbeitsspeicher. Rufgruppenaufträge, persönliche Auswahl und Control-v2-Aufträge liegen in einer eigenen SQLite-Datei.

Start: `php bin/server.php --config=/etc/kienzlefon-t2med/config.toml`; Demo: `php bin/server.php --demo --listen=127.0.0.1:8765`. Schema: [config.example.toml](../config.example.toml). FHIR-Daten liegen unter `/var/lib/kienzlefon-t2med`, Konfiguration und Secrets unter `/etc/kienzlefon-t2med`, jeweils außerhalb des GDT-Shares.

## HTTP-Vertrag

Im Control-v2-Betrieb liefert der gemeinsame Monitor ein leeres `clients`-Feld, den Nebenstellenstatus und verfügbare Zähler. Persönliche Gespräche, Wahl, Vermittlung und Aktenaufruf sind nur über den authentifizierten [App-Proxy](TELEFONIE-3.2-APP.md) zugänglich. Die folgenden Browserfunktionen mit lokaler Client-ID gelten ausschließlich für den eigenständigen AMI-Monitor.

Es gibt keinen Benutzerlogin und keine CORS-Freigabe. Browser-POSTs benötigen gleichen Origin und `X-Kienzlefon-Token` aus dem Bootstrap; native Clients holen dasselbe flüchtige Token. Erlaubte Netze und Hostnamen werden zusätzlich geprüft. Das Token ist kein Benutzerpasswort.

| Methode und Route | Vertrag |
| --- | --- |
| `GET /api/v1/bootstrap` | Token, Clients `{id,label,extension}`, Demo, Version und Autor. |
| `GET /healthz` | Dienststatus, Demo und Version. |
| `GET /api/v1/telephony` | Zeitstempel, AMI-/Stale-Status, Gespräche, Queues, Nebenstellen, Wahl- und Vermittlungsaufträge sowie `call_statistics.today` mit Tageszahl und Wegen. |
| `GET /api/v1/telephony/overview` | Übersicht nach Telefonievertrag 1.0.2 ohne Patienten oder Gespräche; auch im vollständigen Telefonie-GET enthalten. |
| `GET /api/v2/extension-routing/access` | Aktueller Zustand und Rechte der Installation für Normal und ROT. |
| `POST /api/v2/extension-routing` | Mitgliedschaft setzen. Die Middleware ergänzt UUID, Revision, Anlagenlaufzeit und Ablaufdatum. |
| `GET /api/v2/extension-routing/requests/{request_id}` | Auftrag aus Journal, auch nach Middleware-Neustart. |
| `POST /api/v1/lookup` | Reine Rufnummernsuche `{number}`; liefert Lookup-ID, Status und Patienten. |
| `POST /api/v1/patients/search` | Lokale Suche `{query}` nach Name, exakter Patientennummer oder Telefon; maximal 200 Namenstreffer, Telefonkandidaten vollständig. |
| `POST /api/v1/patient-open` | `{client_id,lookup_id,patient_number,request_id}`; validierten Kandidaten atomar als GDT schreiben. |
| `POST /api/v1/calls` | `{client_id,extension,number,request_id}`; zugeordnete eigene Nebenstelle zuerst, danach Ziel. HTTP 202 bedeutet angenommen, nicht verbunden. |
| `POST /api/v1/calls/{id}/retry` | Abgeschlossenen eigenen Wahlauftrag mit neuer UUID wiederholen, wenn Nebenstelle frei und Zustand aktuell ist. |
| `POST /api/v1/calls/{id}/dismiss` | Eigenen Eintrag ausblenden, ohne AMI oder das Gespräch zu verändern. |
| `POST /api/v1/calls/cleanup` | Nur erledigte eigene Einträge ohne Kanäle ausblenden. |
| `POST /api/v1/transfers` | `{client_id,call_id,target_type,target,mode,request_id}`; Zielart intern/extern, Modus direkt/Rückfrage. |
| `POST /api/v1/transfers/{id}/complete`, `/cancel` | Rückfrage nach serverseitiger Zustandsprüfung abschließen oder abbrechen. |
| `POST /api/v1/fhir/import` | T2med-Kontext, fest konfigurierte Basisadresse, Bearer-Token und UUID an den Importer übergeben. |
| `GET /api/v1/fhir/status` | Fortschritt, letztes Ergebnis und Bestandszahlen ohne Patienten oder Token. |

`GET /waehlen`, `/patient-oeffnen` und `/telefonverzeichnis-aktualisieren.php` sind Browser-Einstiege. Der GET selbst mutiert nichts; JavaScript entfernt Aktionsparameter aus der Historie und sendet nach Prüfung höchstens einen POST. `/?view=compact|full&client_id=…` wählt Ansicht und Arbeitsplatz.

Lookup-Status sind `pending`, `resolved`, `ambiguous`, `not_found`, `timeout` und `error`. Mehrere Patienten bleiben getrennt. GDT darf nur die echte Patientennummer aus dem geprüften Lookup verwenden; nie die FHIR-ID.

## Eigenständiger AMI-Monitor

Bei AMI-Verbindung und periodisch werden `CoreShowChannels` und `QueueStatus` abgeglichen; Ereignisse während des Snapshots werden danach angewendet. Ausfall oder unvollständiger Snapshot setzt `stale`. Logische Anrufe, Kanäle, Brücken und Local-Kanalpaare bleiben getrennt.

Für eingehende Lookup-Anfragen setzt die Middleware nach bestätigten `Setvar`-Aktionen `LOOKUP_RESULT_ID`, `LOOKUP_NAME`, `LOOKUP_STATUS` und zuletzt `LOOKUP_DONE=1`. Nur ein eindeutiger Patient liefert den echten Namen; bei Mehrdeutigkeit bleibt `LOOKUP_NAME` leer. Asterisk wartet höchstens eine Sekunde und übernimmt nur rechtzeitige Ergebnisse.

Click-to-Dial verwendet `Originate` zuerst zu `PJSIP/<extension>` und wählt das Ziel nach Annahme. Es wird weder ein künstlicher Rückrufname noch die Zielnummer als Anzeigename gesetzt. UUIDs verhindern versehentliche Wiederholung; ein ungewisses Ergebnis wird nicht automatisch erneut gesendet.

Konfigurierte interne Ziele nutzen `Originate` mit `Application: Dial` und `Data: PJSIP/<Ziel>,<Rufzeit>,f(<eigene Nebenstelle>)`; externe Ziele bleiben im konfigurierten Click-to-Dial-Kontext. Die eigene Nebenstelle wird als Anrufernummer an das interne Ziel übergeben ([Asterisk Dial](https://docs.asterisk.org/Asterisk_20_Documentation/API_Documentation/Dialplan_Applications/Dial/)). Eigene Zielnebenstelle, belegter eigener Anschluss und `stale` werden abgewiesen. Vermittlung bindet sich serverseitig an das eigene laufende Gespräch; frei übergebene AMI-Kanalnamen sind unzulässig.

## FHIR, APS und GDT

Die optionale [Anruf- und Wegestatistik](ANRUFSTATISTIK.md) verarbeitet ausschließlich definierte Dialplan-UserEvents und speichert technische Eingangskennungen getrennt in `call-statistics.sqlite`. AMI-Snapshots und HTTP-GETs zählen nicht. Erfassungslücken bleiben als `partial` sichtbar; die Live-Telefonie kann gleichzeitig wieder aktuell sein.

Der FHIR-Importer liest paginiert `GET /Patient`. Nur ein vollständiger validierter Lauf ersetzt die SQLite-Datei. Die separate Binary `kienzlefon-connect` erhält den Bearer-Token über stdin und ergänzt für jede HTTPS-Anfrage den eingebetteten Kienzlefon-API-Key. Der TEMP-Suchindex normalisiert Namen und Rufnummern, ergänzt den Ortsnummern-Endvergleich und wird beim Dienststart aus Originalwerten aufgebaut.

APS-Altbetrieb: `POST /aps/rest/praxis/patient/suche/find` mit Basic Auth und `{suchmaske, ignoreSichtbarkeit:false}`. Es werden keine weiteren APS-Stammdaten-Endpunkte vorausgesetzt.

Die Praxis-App verwendet den nummerierten Unterordner der bestätigten Nebenstelle. Der eigenständige Monitor nutzt weiter die konfigurierten Clientverzeichnisse. Die Middleware veröffentlicht `AUFRUFi.gdt` als ID-only-Satztyp 6301 mit CRLF und korrekten Byte-Längen. Eine temporäre Datei auf demselben Dateisystem wird atomar umbenannt und ersetzt die vorhandene Importdatei. Lokale Clients speichern nur Middleware-URL, Client-ID und Nebenstelle und registrieren `tel:` sowie `callto:`; APS-/AMI-Zugangsdaten bleiben auf dem Server.

## Anlagensteuerung und App

`TelephonyControl` liest die Zähler alle zwei Sekunden. Ab zehn Sekunden ohne gültigen Stand sind die Daten unbekannt. Die Rufgruppenschaltung funktioniert unabhängig von Live-Zählern, Telefonwahl und GDT. `RoutingJournal` speichert den Auftrag vor dem POST. Offene Ergebnisse werden auf Anfrage per GET mit derselben UUID abgeglichen. Der Dienst prüft die Rechte auch beim Abruf gespeicherter Ergebnisse. Fon prüft Freigaben, Revision und letzten Teilnehmer beim Anwenden.

Der Basis-Bearer authentifiziert die Übersicht und die Rufgruppenrouten. Der App-Proxy nutzt eigene Schlüssel für Patientensuche und Telefonie.
Ein Bearer-Zugriff fällt niemals in Patienten-, Wahl-, Vermittlungs- oder
GDT-Funktionen durch. Schlüsselrotation wird ohne Browser-Geheimnisse unterstützt.
Konfiguration und Abnahme: [Telefonie-Steuerung](TELEFONIE-STEUERUNG.md).
