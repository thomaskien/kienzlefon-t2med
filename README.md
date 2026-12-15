[![Demovideo: kienzlefon und T2med – zum Abspielen anklicken](https://i.ytimg.com/vi/kX2JQL1cnUw/maxresdefault.jpg)](https://youtu.be/kX2JQL1cnUw)

# kienzlefon-t2med

Anrufer erkennen, Gespräche und Warteschlangen überblicken, direkt wählen und die passende T2med-Akte öffnen: kienzlefon-t2med verbindet Asterisk mit T2med über eine zentrale Middleware.

**Version 1.8.3 · von Dr. Thomas Kienzle** · [MIT-Lizenz](LICENSE) · [Änderungen](CHANGELOG.md)

[Installation](docs/INSTALLATION.md) · [FHIR und T2med-Aufruf](docs/FHIR.md) · [Bedienung und Weblinks](docs/WEB.md) · [Desktop-Clients](docs/CLIENTS.md) · [Asterisk](docs/AMI_DIALPLAN.md)

[Anrufe heute und Wege-Statistik: Einrichtung und App-Schnittstelle](docs/ANRUFSTATISTIK.md)

[Normal/ROT und Live-Zahlen einrichten](docs/TELEFONIE-STEUERUNG.md)

[Gemeinsamer Telefonievertrag v1](docs/telefonie-v1/README.md) – Datenformat der bisherigen Übersicht und Anrufzahlen.

> Seit Version 1.6.0 verwendet der Middleware-Server für den Telefonbuchimport Kienzlefon Connect mit dem T2med-API-Key für Kienzlefon. [FHIR einrichten](docs/FHIR.md)
>
> **Änderung gegenüber dem Video:** Die Software verwendet in der aktuellen Standardkonfiguration **kein APS mehr**, sondern FHIR. Die Anbindung erfolgt damit innerhalb der Spezifikationen von T2med.

## Oberfläche

Mit Control v2 zeigt der gemeinsame Monitor Nebenstellen und Zähler. Das eigene Telefon wird persönlich in der Praxis-App gewählt. Die folgenden Screenshots und Arbeitsplatzfunktionen beziehen sich auf den eigenständigen AMI-Monitor.

Die Übersicht zeigt Warteschlangen, Gespräche und Nebenstellen. Die Suche findet Patienten nach Name, Patientennummer oder Telefonnummer; mehrere Treffer bleiben zur Auswahl getrennt. Ein Klick auf einen Patienten übergibt dessen Akte per GDT an den gewählten Arbeitsplatz.

![Vollständige Telefonieübersicht](docs/images/telefonieuebersicht.png)

Die Kompaktansicht zeigt eigene Gespräche und Wartende. Nebenstellen stehen als **FREI** (grün), **klingelt** (gelb) oder **BELEGT** (rot) bereit. Ein Klick auf eine andere konfigurierte Nebenstelle wählt sie direkt über den eigenen ausgewählten Arbeitsplatz: zuerst das eigene Telefon abheben, danach wird das Ziel gerufen.

![Kompaktansicht](docs/images/kompaktansicht.jpg)

Der Pfeil **↪** am eigenen verbundenen Gespräch öffnet die Vermittlung zu einer Nebenstelle oder externen Nummer, direkt oder mit Rückfrage.

Mit **Kienzlefon ab 3.2** laufen Gespräche, Nebenstellen, Live-Zähler, Rufgruppen und Anrufstatistik über einen einzigen Control-v2-Zugang. Die Verbindung funktioniert lokal und über das Praxisnetz oder VPN. Die App spricht nur mit der Middleware. Nach der Dienstfreigabe kann jeder angemeldete Benutzer sein Telefon aus dem aktuellen Fon-Verzeichnis wählen. Für die [freie Telefonwahl](docs/TELEFONIE-3.2-APP.md) genügt die logische Nummer. Für [Normal und ROT](docs/TELEFONIE-STEUERUNG.md) gilt ab Kienzlefon 3.2.3, Middleware 1.8.2 und Praxis-App 3.9.9 das Recht der gekoppelten Installation. Jeder angemeldete App-Nutzer kann im erlaubten Umfang schalten, auch ohne Telefonwahl oder GDT-Ziel. Dafür müssen Fon, Middleware und App den neuen Rufgruppenvertrag unterstützen.

Bei **300 Hausbesuch** ruft Fon zuerst das Handy an und wählt nach der Netzannahme unmittelbar das Ziel mit der Praxisnummer. Die private Mobilnummer bleibt in Fon. [Einrichtung und Umstellung](docs/INSTALLATION.md#freie-telefonwahl-mit-kienzlefon-32)

![Vermittlungsdialog](docs/images/vermittlung.jpg)

*Die Screenshots zeigen einen älteren Oberflächenstand. Bedienung und Statusangaben in der Dokumentation gelten für 1.5.1.*

## Aufbau

- **Asterisk / kienzlefon:** Gespräche, Warteschlangen, AMI und Dialplan; Einrichtung im [kienzlefon-Projekt](https://github.com/thomaskien/kienzlefon).
- **T2med / FHIR:** stößt einen vollständigen Patientenabruf an; danach sucht die Middleware lokal in SQLite.
- **Middleware:** PHP-CLI-Dienst unter systemd, Weboberfläche/API, Control v2, Telefonverzeichnis und GDT.
- T2med verwendet für die Kalenderanbindung das am jeweiligen Rechner konfigurierte GDT-Verzeichnis.

Unterstützt werden Debian 12+, Ubuntu 24.04+ und Raspberry Pi OS Bookworm+ mit PHP 8.2+. Ein zusätzlicher Webserver ist nicht erforderlich. Die Oberfläche hat keine Benutzeranmeldung und gehört in ein abgeschottetes Praxisnetz.

FHIR ist die Standardquelle. APS bleibt nur als ausdrücklich aktivierter Altbetrieb erhalten. GDT wird weiterhin für den Aktenaufruf verwendet.

## Schnellstart

1. In [Kienzlefon 3.2.2](https://github.com/thomaskien/kienzlefon/releases/tag/v3.2.2) den Control-Zugang und die App-Telefonie für aktuelle und künftige Nebenstellen freigeben. Für ältere Anlagen gelten der [Asterisk-Vertrag](docs/AMI_DIALPLAN.md) und die [Transfer-Ergänzung](docs/TRANSFER_HANDOFF.md).
2. Middleware installieren:

   ```sh
   git clone https://github.com/thomaskien/kienzlefon-t2med.git
   cd kienzlefon-t2med
   sudo bash installer/install.sh
   ```

3. In T2med den Aufruf **Telefonverzeichnis aktualisieren** gemäß [FHIR-Anleitung](docs/FHIR.md) anlegen und einmal ausführen.
4. Bei der Einrichtung die freie Telefonwahl aus Fon wählen. Im Menü können bei Bedarf GDT-Ziele für T2med angelegt werden. Für den Aktenaufruf in T2med die GDT-Vorlage importieren. [Vorlage herunterladen](https://raw.githubusercontent.com/thomaskien/kienzlefon-t2med/main/docs/templates/GDTGeraet_Telefonaufruf_Konfiguration.json) · [Importanleitung](docs/INSTALLATION.md#gdt-vorlage-in-t2med-importieren)
5. In der kompatiblen Telepraxis-App ein eigenes Telefon auswählen. Wahl, Vermittlung und bei Bedarf den Aktenaufruf prüfen. Die lokale Middleware-Webansicht ist unter `http://<Middleware-Server>:8766/` erreichbar.

Details zu Installation, Updates, Samba und Diagnose stehen in [Installation und Betrieb](docs/INSTALLATION.md). Die Bedienung einschließlich Rückrufaufträgen, Vermittlung und Weblinks beschreibt [Oberfläche und Weblinks](docs/WEB.md).

Die Middleware unterstützt die [Modulschnittstelle 1 des Kienzle-Universalinstallers ab 1.13](docs/INSTALLATION.md#modulschnittstelle-1). Ohne Argumente öffnet der Installer das eigene Menü. `--status` meldet den lokalen Bestand als JSON, `--pruefen` prüft die Voraussetzungen ohne Änderungen.

## Aktualisieren und Demo

[Direktes Update auf 1.8.3](docs/INSTALLATION.md#update-auf-183) · Für den [Aktenaufruf in der Praxis-App](docs/TELEFONIE-3.2-APP.md#aktenaufruf-mit-der-gewählten-nebenstelle) bestimmt das persönlich gewählte Telefon den GDT-Ordner. Bei Nebenstelle 300 legt die Middleware den Unterordner `300` beim ersten gültigen Aktenaufruf an. T2med muss diesen Ordner überwachen. Die App muss die Übergabe der bestätigten Telefonwahl unterstützen.

```sh
git pull --ff-only
sudo bash installer/install.sh --update
```

Beim Umstieg von einer älteren APS-Version auf FHIR anschließend in T2med **Telefonverzeichnis aktualisieren** ausführen. Erst nach dem ersten erfolgreichen Abgleich ist die Patientensuche verfügbar.

Für geänderte Verbindungen oder Arbeitsplätze `--konfigurieren` verwenden. Die Konfiguration liegt in `/etc/kienzlefon-t2med/config.toml`, der Dienst heißt `kienzlefon-t2med.service`.

Eine lokale Demo mit fiktiven Daten startet auf Port **8765** ohne Telefonate und GDT-Dateien:

```sh
composer install
php bin/server.php --demo --listen=127.0.0.1:8765
```

Danach `http://127.0.0.1:8765/` öffnen. Tests und praktische Abnahme: [docs/TESTING.md](docs/TESTING.md); technische Schnittstellen: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).
