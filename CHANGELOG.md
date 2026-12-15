# Änderungen

## [1.8.3](https://github.com/thomaskien/kienzlefon-t2med/releases/tag/v1.8.3) · 16. Dezember 2026

### GDT-Aktenaufruf über das gewählte Telefon

- Ein Klick auf den Patientennamen konnte trotz gewähltem Telefon mit `gdt_unassigned` scheitern. Die Middleware verwendet jetzt die bestätigte persönliche Nebenstelle als GDT-Ziel. Eine zusätzliche Rechnerzuordnung entfällt für die Praxis-App.
- Beim ersten gültigen Aktenaufruf legt die Middleware den fehlenden Unterordner an, etwa `300/AUFRUFi.gdt` für Hausbesuch. Die Telefonwahl und das Wählen einer Rufnummer erzeugen keine Datei.
- Vor der Übergabe prüft die Middleware Patiententreffer und Telefonwahl erneut. Eine veraltete oder fremde Auswahl wird abgewiesen. Die konfigurierten Ziele des eigenständigen Anrufmonitors bleiben erhalten.

Das [Update auf 1.8.3](docs/INSTALLATION.md#update-auf-183) ist von 1.8.2 direkt möglich. Für den Namensklick muss die Praxis-App den Modus `selected_extension` unterstützen und T2med den Ordner der gewählten Nebenstelle überwachen.

[Installationspaket](https://github.com/thomaskien/kienzlefon-t2med/releases/download/v1.8.3/t2med-1.8.3.tar.gz) · [SHA-256](https://github.com/thomaskien/kienzlefon-t2med/releases/download/v1.8.3/t2med-1.8.3.tar.gz.sha256)

## [1.8.2](https://github.com/thomaskien/kienzlefon-t2med/releases/tag/v1.8.2) · 15. Dezember 2026

### Normal und ROT ohne Arbeitsplatzbindung

- Angemeldete Nutzer der Praxis-App können Nebenstellen bei Normal und ROT an- und abmelden, auch ohne eigenes Telefon oder GDT-Ziel. Der gemeinsame Monitor zeigt die bestätigte Teilnahme an.
- Die Middleware prüft das Dienstrecht `routing`, die zentrale Fernsteuerung und die Freigabe je Nebenstelle, Gruppe und Richtung. Das letzte Mitglied einer Gruppe bleibt geschützt.
- Geht eine Antwort verloren, wird der Auftragsstatus über die gespeicherte Kennung abgefragt. Fehlt der App diese Kennung, liest sie den Gruppenstand neu. Die Schaltung wird nie automatisch wiederholt.

### Update und Berechtigungen

Ein [direktes Update auf 1.8.2](docs/INSTALLATION.md#update-auf-182) ist von 1.8.1 und 1.5.8 möglich. Die bestehende Control-v2-Kopplung, die persönliche Telefonwahl, GDT-Ziele und Samba-Freigaben bleiben erhalten.

**Bisherige Bedienerlisten entfallen.** Das Recht `routing` gilt für alle angemeldeten Nutzer der freigegebenen App, auch bei einer zuvor leeren oder eingeschränkten Liste. Ohne dieses Dienstrecht bleibt die Schaltung gesperrt.

Für die [neue Rufgruppenschaltung](docs/TELEFONIE-STEUERUNG.md) werden Kienzlefon ab 3.2.3 und die Praxis-App ab 3.9.9 benötigt. Wer die Schaltung nutzt, sollte die drei Pakete gemeinsam einplanen und in der Reihenfolge **Fon → Middleware → App** aktualisieren. Bei gemischten Ständen bleibt die Schaltung gesperrt.

[Installationspaket](https://github.com/thomaskien/kienzlefon-t2med/releases/download/v1.8.2/t2med-1.8.2.tar.gz) · [SHA-256-Prüfsumme](https://github.com/thomaskien/kienzlefon-t2med/releases/download/v1.8.2/t2med-1.8.2.tar.gz.sha256)

## [1.8.1](https://github.com/thomaskien/kienzlefon-t2med/releases/tag/v1.8.1) · 15. Dezember 2026

### Änderungen seit dem GitHub-Release 1.5.8

- In der Praxis-App wählt jeder angemeldete Benutzer seine Nebenstelle persönlich aus. Das gilt auch für neue Nebenstellen und externe Ziele wie 300 „Hausbesuch“. Für die Telefonwahl entfallen die Einrichtung pro Rechner, die IP-Zuordnung und der bisherige Kopplungsdienst.
- Die App-Telefonie nutzt Control v2 für die Übersicht, das Wählen und das Vermitteln mit oder ohne Rücksprache. Bei einer unterbrochenen Verbindung prüft die Middleware den Auftragsstatus und löst keine zweite Wahl aus.
- Der gemeinsame Monitor zeigt den Nebenstellenstatus. Die GDT-Zuordnung für den T2med-Aktenaufruf und die Rechte für Normal und ROT bleiben unabhängig von der Telefonwahl.
- Der Telefonbuchimport verwendet das serverseitige Programm `kienzlefon-connect`. Das Installationspaket enthält Connect und den FHIR-Importer für Linux auf amd64 und arm64.
- Der Universalinstaller erkennt das Modul über Modulschnittstelle 1. Die Paketprüfung war mit den Versionen 1.13 und 1.14 erfolgreich.

### Update von 1.5.8 auf 1.8.1

**Die Middleware lässt sich direkt von 1.5.8 auf 1.8.1 aktualisieren.** Eine Zwischenversion ist nicht erforderlich.

Wer von Kienzlefon 2.7 kommt und die App-Telefonie nutzen möchte, aktualisiert zuerst auf [Kienzlefon 3.2.2](https://github.com/thomaskien/kienzlefon/releases/tag/v3.2.2), dann die Middleware auf 1.8.1. Anschließend [Control v2 für die Praxis-App einrichten und prüfen](docs/INSTALLATION.md#freie-telefonwahl-mit-kienzlefon-32). Eine bereits aktive freie Telefonwahl bleibt erhalten.

## Entwicklung zwischen 1.5.8 und 1.8.1

Die folgenden Einträge dokumentieren interne Entwicklungsstände. Alle für das Update benötigten Änderungen sind in 1.8.1 enthalten.

### 1.8

- Mit Kienzlefon 3.2 kann jeder angemeldete App-Benutzer direkt eine aktuelle Nebenstelle wählen. Neue SIP- und externe Telefone stehen nach dem Verzeichnisabgleich zur Verfügung.
- Die Middleware prüft das eigene Telefon in Fon und trennt Sitzungen, Aufträge und Rücksprachen. Nach einer Unterbrechung kann die App die bestätigte Wahl wiederverwenden. Eine neu angelegte Nummer übernimmt keine alten Aufträge.
- GDT-Ziele für den T2med-Aktenaufruf und Freigaben für Normal und ROT bleiben getrennt. Die Telefonie funktioniert ohne GDT.
- Der Installer behält beim Update den bisherigen Modus bei. Die Umstellung einer bestehenden Control-v2-Verbindung benötigt eine Leseprobe, eine freie Anlage und eine ausdrückliche Bestätigung.
- [Schnittstelle für den App-Proxy](docs/TELEFONIE-3.2-APP.md). Modulschnittstelle 1 für Universalinstaller 1.13.

### 1.7

- Ein Control-v2-Zugang für Kienzlefon ab 3.1 verbindet die Middleware lokal oder über das Praxisnetz mit der Anlage. Telefonie, Zähler, Rufgruppen, Anrufstatistik und Belegungsprüfung laufen über denselben Zugang.
- Der Installer fragt Bind-IP, Fon-Ziel, optionale Quell-IP, Zertifikatfingerabdruck und Einmalcode ab. Eine bestehende Einrichtung behält bei einem Update ihren bisherigen Modus. Die Umstellung erfolgt im Konfigurationsmenü.
- Die App-API bleibt erhalten. Die Nebenstellenübersicht funktioniert ohne eigenes Telefon. Bei Änderung der Rechte, Anlage oder Revision verwirft die Middleware veraltete Arbeitsplatzdaten.
- Das Paket verwendet Modulschnittstelle 1 für Universalinstaller 1.13.

### 1.6.2

- Automatische lokale Kopplung mit Kienzlefon ab 3.0.2 bei Installation, Update und erneuter Konfiguration. Die Modulschnittstelle 1 für den Universalinstaller 1.13 bleibt erhalten.
- Ein separater Verzeichniszugang liefert Status und Beschriftungen auch ohne gebundenen Arbeitsplatz. Nach der Kopplung laufen alle Gespräche über Control v2, Zähler und Rufgruppen über v1 und die Eingangsstatistik über AMI.
- Die laufende Middleware prüft Verzeichnis, freigegebene Arbeitsplätze, Anlagenkennung, Revision, Epoche und Statistik. Beim Abbruch ist die zuvor aktive Zuordnung wiederherstellbar. Bei einem Ausfall verfallen die Statusanzeigen und die Wahl bleibt gesperrt.
- Der App-Proxy erhält Angaben zur Verfügbarkeit von Übersicht, Arbeitsplatzbindung und Telefon. [Schnittstelle für App 3.9.3](docs/TELEFONIE-3.0-APP.md#version-erkennen)

### 1.6.1

Der Installer unterstützt die gemeinsame Modulschnittstelle 1 für den Kienzle-Universalinstaller ab 1.13. Er bietet ein eigenes Menü, die Bestandsabfrage als JSON, eine lesende Vorprüfung und getrennte Aufrufe für Installation, Update und Konfiguration. Das Manifest nennt die beiden Funktionen `middleware` und `app_anbindung`.

Beim Update bleiben die eingerichteten Funktionen, Zugangsdaten, Arbeitsplätze und der Betriebszustand des Dienstes erhalten. Der Installer erkennt unterbrochene Aktualisierungen, sichert den alten Stand und veröffentlicht den technischen Modulstatus erst nach den Funktionsprüfungen. Vor einem Quellenwechsel oder dem Entfernen von Arbeitsplätzen fragt er nach den konkreten Auswirkungen. Die Prüfungen umfassen belegte Telefoniekanäle, AMI, konfigurierte Control-Zugänge und die lokale App-Anbindung. [Ablauf und Wiederherstellung](docs/INSTALLATION.md#modulschnittstelle-1)

### 1.6.0

Für Kienzlefon 3.0 unterstützt die Middleware logische Nebenstellen mit externem Ziel. Control v2 liefert die Arbeitsplatzzuordnung, Rufabschnitte, Anrufzustände und erlaubten Vermittlungsaktionen. Die Patientensuche verwendet die freigegebene Gegenstelle. Bei unklarer Antwort liest die Middleware den Auftragsstand erneut. Die [App-Schnittstelle](docs/TELEFONIE-3.0-APP.md) beschreibt den separaten Gesprächszugang und die Arbeitsplatzbindung.

Der Telefonbuchimport verwendet auf dem Middleware-Server die separate Verbindungs-Binary `kienzlefon-connect` mit dem T2med-API-Key für Kienzlefon. Der Installer richtet Connect und Importer für Linux amd64 und arm64 ein.

## 1.5.8

Die Aktentreffer für die Praxis-App enthalten Vorname und Nachname als getrennte Felder. Damit kann die App auch mehrteilige Namen in der Reihenfolge „Nachname, Vorname“ anzeigen.

## 1.5.7

Die Praxis-App erhält einen eigenen Lesezugang zur Rufnummernsuche und einen separaten Zugang für Arbeitsplatzgespräche, Wählen, Vermitteln und das Öffnen eines bestätigten Aktentreffers. Der FHIR-Import übernimmt vollständige Geburtsdaten für die Aktentreffer.

Bei einem Rufgruppenanruf meldet die Middleware das Klingeln an den tatsächlich gerufenen Arbeitsplätzen bereits während der Wartezeit. Für klingelnde und angenommene Gespräche liefert sie die einzelnen T2med-Aktentreffer.


## 1.5.6 · Rufgruppen für authentifizierte Praxis-Arbeitsplätze

Mit Kienzlefon 2.6.11 koppelt die lokale Einrichtung einen eigenen Rufgruppenschlüssel. Die Praxis-App kann den wirksamen Arbeitsplatzumfang abrufen. Bei administrativ freigegebenem „Alle Arbeitsplätze“ können auch neue authentifizierte Plätze die erlaubten Richtungen bedienen. Ausgewählte Plätze, Lesezugänge, Gruppenschutz und Arbeitsplatzbindung der Ergebnisse bleiben wirksam. Den HTTP-Vertrag beschreibt [die Anbindungsdokumentation](docs/TELEFONIE-STEUERUNG.md).

## 1.5.5 · Anrufzähler bei lokaler Vollinstallation

Mit Kienzlefon ab 2.6.10 richtet die lokale Vollinstallation alle vier App-Zähler ein. Fon und Middleware verwenden dieselbe Anlagenkennung. Ein eigener privater Control-Schlüssel erlaubt das Lesen der Live-Zähler. Die Abschlussprüfung liest Warteschleife, IVR, AI und den Berliner Tageszähler über den installierten App-PHP-Proxy.

Bei einer bisherigen localhost-Standardkonfiguration ergänzt die Einrichtung die lokale IP-Adresse für den Zugriff auf das Telefonverzeichnis aus T2med. Die HTTP-Fehlermeldung unterscheidet eine nicht freigegebene Zieladresse vom gesperrten Quellnetz.

## 1.5.4 · Nebenstellen auswählen und FHIR per IP einrichten

- Bei der Erstinstallation genügt die IP-Adresse des T2med-Servers. HTTPS, Port 16567 und der FHIR-Pfad sind vorgegeben. Enter übernimmt bei einer Neukonfiguration die vorhandene Adresse.
- Das nummerierte Arbeitsplatzmenü zeigt für jede angebotene Nebenstelle den Zustand. Gewählte Menünummern schalten die Plätze um. Der Startpfad für die Telepraxis-App setzt den Bearbeiter auf die Nebenstellennummer. Die Auswahl bleibt für spätere Änderungen gespeichert.
- Bei der Ersteinrichtung des App-Zugangs erzeugt der Installer zuerst den privaten Dienstschlüssel. Anschließend prüft er die vollständige Konfiguration als Dienstbenutzer. Ein Update verwendet den bestehenden Schlüssel.

## 1.5.3 · Nebenstellennummer als Arbeitsplatz

Die Erstinstallation übernimmt die Nebenstellen aus der Fon-Übergabe als Arbeitsplätze mit gleichnamigem GDT-Ordner. Enter schließt die optionale Ergänzung weiterer Plätze ab. In der Telepraxis-App verwendet die Person am Telefon ihre Nebenstelle als Platz und ihren eigenen Namen als Benutzer. Der Installer kann für eine eingegebene Nummer und einen Namen auch den passenden App-Startpfad ausgeben.

Bei neuen FHIR- und APS-Verbindungen ist die Serverzertifikatsprüfung standardmäßig aus. Sie lässt sich während der Einrichtung aktivieren. Updates übernehmen die bisherige Zertifikatsprüfung und vorhandene Arbeitsplatzzuordnungen.

## 1.5.2 · Nebenstellenanzeige der Praxis-App

Der Installer richtet den lokalen App-Dienstzugang ein. Jede Dienstidentität liest ihre eigene Schlüsseldatei mit Modus 0600. Ein Update verwendet den vorhandenen Dienstschlüssel. Bei installierter lokaler App prüft der Installer deren Nebenstellenliste. Für einen externen App-Server erlaubt `--app-source-ip` eine einzelne zusätzliche Quelladresse. Neue App-Zugänge zeigen Nebenstellen an, Schaltrechte erfordern freigegebene Arbeitsplätze.

## 1.5.1 · noch nicht veröffentlicht

- Der Installer akzeptiert bei vorhandenem Samba `server role = auto`, wenn der vollständige `testparm -s`-Aufruf erfolgreich ist und auf stderr eindeutig `Server role: ROLE_STANDALONE` meldet. Damit kann er auf einem Kienzlefax-Server die GDT-Freigabe ergänzen und die vorhandene Fax-Konfiguration beibehalten. Eine Domänenrolle oder eine fehlende oder widersprüchliche Bestätigung führt zum Abbruch vor Samba-Änderungen.

## 1.5.0 · noch nicht veröffentlicht

- Normal-/ROT-Schalter in Voll- und Kompaktansicht gemäß administrativen Freigaben; letzter Teilnehmer bleibt geschützt.
- Control-Client nach Vertrag 1.0.2, Live-Zahlen und Wege-Tooltip; veraltete oder fehlende Daten sperren die Steuerung.
- Eng begrenzte App-API und dauerhaftes Auftragsjournal; verlorene Antworten werden mit derselben UUID abgefragt, ohne automatischen erneuten Versand.
- Neue Module standardmäßig deaktiviert; Installer erhält Einstellungen und prüft den aktivierten Anlagendienst. Anlage und App müssen separat bereitgestellt und gemeinsam abgenommen werden.
- Optionaler dauerhafter Tageszähler und Wege-Auswertung über `call_statistics.today` in der Telefonie-API. Grundlage sind neue, explizite Asterisk-Eingangs- und Wegeereignisse.
- Eigene SQLite-Datei, Deduplizierung, Berliner Tagesgrenzen und Kennzeichnung ungefährer Werte nach Erfassungslücken. Keine Nachberechnung von Ausfällen.
- Konfiguration, Installer, Tests und Übergabe für den Tooltip der separat entwickelten App ergänzt; Dialplan-Vorlage muss vor Aktivierung eingebunden werden.

## 1.4.3 · 2026-10-12

- Nebenstellen zeigen FREI grün, klingelt gelb und BELEGT rot; ein Klick wählt über den ausgewählten Arbeitsplatz.
- Wahlhilfe zeigt bei eindeutiger Rufnummernzuordnung den Namen aus dem FHIR-Bestand, sonst eine leere Namensangabe.
- Kompakte Fußzeile: „kienzlefon v1.4.3 von Dr. Thomas Kienzle“.
- Hinweis zum Demo-Key (100 Requests), gestraffte Dokumentation und T2med-Einrichtung unter „Drittanbieter konfigurieren“. Beide Übergaben (`?` und `#`) sind praktisch bestätigt.
- Kurze Hinweise zum ersten und erneuten FHIR-Abgleich, einheitlicher Middleware-Port 8766 in Beispielen und MIT-Lizenz ergänzt.

## 1.4.2 — 12.10.2026

- Gemeinsames Suchfeld für Patientennamen, Namensbestandteile, Patientennummern und Telefonnummern. Vor- und Nachname funktionieren in beliebiger Reihenfolge, einschließlich Umlautschreibweisen wie Müller/Mueller.
- Patienten ohne Telefonnummer werden gefunden. Akten werden aus der Trefferliste ausgewählt; die automatische Anruferkennung verwendet weiterhin ausschließlich Telefonnummern.
- Namen können keine Wählanfrage auslösen. Breite Namenssuchen zeigen bis zu 200 Treffer mit Hinweis zum Präzisieren; Rufnummerntreffer bleiben vollständig.
- „Telefonverzeichnis über FHIR aktualisieren“ benennt die Schnittstelle prominent in Überschrift und Einleitung.

## 1.4.1 — 12.10.2026

- Ortsnummern ohne Vorwahl werden ab drei Ziffern über ihr vollständiges Rufnummernende erkannt. Alle passenden Akten bleiben auswählbar, auch bei unterschiedlich langen oder zusätzlich vollständigen Treffern.
- Vorhandene FHIR-Bestände verwenden die Erkennung ohne erneuten Import. Originalwerte und Importzeit bleiben erhalten.
- Statusseite zählt nutzbare Ortsnummern mit und erklärt die Erkennung; gespeicherte, nicht nutzbare Werte werden eindeutig benannt.

## 1.4.0 — 12.10.2026

- FHIR ersetzt APS als Standardquelle. APS bleibt ausdrücklich aktivierbar; GDT verwendet unverändert die echte Patientennummer.
- T2med-Browserstart mit Query (`?`) und Fragment (`#`), Statusseite mit Fortschritt, Bestandszahl, Alter und Fehlern.
- Serverseitige Linux-Binary mit eingebettetem Demo-API-Key; kurzlebiger Bearer-Token ausschließlich über Arbeitsspeicher und stdin.
- Vollständiger paginierter Import, atomarer SQLite-Bestand, Schutz vor parallelen Importen und Erhalt des bisherigen Bestands bei Fehlern.
- Mehrfachtreffer bleiben getrennt; fehlende Patientennummer sperrt den Aktenaufruf. Nicht zuordenbare Telefonwerte werden gezählt.

## 1.3.6 – 12.10.2026

- Rückrufaufträge mit „Nochmal versuchen“, „Löschen“ und „Liste bereinigen“. Löschen betrifft die Historie; laufende Gespräche und der Schutz vor doppelten Wählaufträgen bleiben erhalten. Wiederholen verwendet die ursprüngliche Rufnummer und Nebenstelle und ist nur nach abgeschlossenem Auftrag und bei freier Nebenstelle möglich.
- Verwaiste Wählstatus werden nach einem vollständigen AMI-Bestandsabgleich abgeschlossen. Laufende und ungewisse Aufträge verlieren ihren Doppelanrufschutz nicht mehr nach zehn Minuten.
- Footer in beiden Ansichten mit Autor „Dr. Thomas Kienzle“ und installierter Version.
- Kein separater Vermittlungsbereich in der Kompaktansicht; aktive Rückfragen bleiben in der vollständigen Übersicht bedienbar. Rückrufknopf aus den Details laufender Anrufe entfernt.

## 1.3.5 – 12.10.2026

- `tel:`-/`callto:`-Handler für Windows, macOS und Linux senden den Wählauftrag direkt an die Middleware, ohne Rückfrage, Browserfenster oder Erfolgsmeldung. Vor dem Auftrag wird die Arbeitsplatzzuordnung geprüft; Fehler bleiben sichtbar, Aufträge werden nicht automatisch wiederholt.
- Bestehende lokale Clients durch erneuten Aufruf ihres Installers aktualisieren. Ein normaler App-Start öffnet weiterhin die Kompaktübersicht.

## 1.3.4 – 12.10.2026

- macOS-Installer erzeugt eine fehlende `CFBundleIdentifier` korrekt und signiert die fertige App einschließlich Protokollregistrierung und Python-Helper neu. Die Konfiguration wird erst nach erfolgreichem App-Aufbau und LaunchServices-Registrierung gespeichert.
- Native macOS-Bundleprüfung für Erstinstallation und vorhandene Metadaten, auch in GitHub Actions.

## 1.3.3 – 12.10.2026

- Installer zeigt beim Start die Programmversion aus der zentralen Versionsdatei an, auch bei `--dry-run` und `--help`.
- Rein numerische Client-IDs wie `201` werden im Installer akzeptiert und von der Bootstrap-API immer als Zeichenkette geliefert. Arbeitsplatzwahl, Aktenaufruf und Telefonie-App behalten dadurch die korrekte Zuordnung; führende Nullen bleiben erhalten.

## 1.3.2 – 12.10.2026

- Click-to-Dial sendet die Zielrufnummer als Anzeigenamen an die Nebenstelle. Der feste Name „Rueckruf“ wird nicht mehr übertragen, damit er nicht als Name zur Zielnummer gespeichert werden kann. Bereits gespeicherte Telefonanzeigen werden dadurch nicht rückwirkend geändert.

## 1.3.1 – 12.10.2026

- Getrennte Bereiche für Gespräche und Warteschlange; „Alle Gespräche“ / „Eigene Gespräche“ als Umschalter.
- Geburtsdatum ungefettet direkt hinter dem Patientennamen in der Kompaktansicht.
- Vermittlung über einen kleinen Pfeil: intern/extern, direkt oder mit Rückfrage; Abschluss und Rückkehr zum Anrufer anhand des AMI-Zustands. Erfordert die ergänzte Einrichtung im Telefonprojekt, siehe `docs/TRANSFER_HANDOFF.md`.
- Eine noch nicht importierte GDT-Datei wird atomar durch den neuesten Aktenaufruf ersetzt. Wiederholung desselben Auftrags schreibt eine neuere Datei nicht zurück.

## 1.3 – 12.10.2026

- Kompaktansicht: „Alle Gespräche“ zeigt auf Wunsch Verbindungen aller Nebenstellen. Die Auswahl bleibt während der Tab-Sitzung auch nach Neuladen erhalten.
- Patientensuche: nationale Rufnummern sowie `+49…`, `0049…` und `49…` verwenden dieselben APS-Suchvarianten und denselben Cache.
- Versionsanzeige im Menü, in Bootstrap/Health-API und über `bin/server.php --version`.
- Serverkonfiguration in TOML mit Übernahme bestehender JSON-Konfigurationen.
- Installer fragt bei bestehenden Installationen nach gewünschten Änderungen und bietet bisherige Werte an.
