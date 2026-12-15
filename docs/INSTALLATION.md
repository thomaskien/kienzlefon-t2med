# Installation und Betrieb

[← Projektübersicht](../README.md) · [FHIR einrichten](FHIR.md) · [Bedienung](WEB.md) · [Desktop-Clients](CLIENTS.md)

FHIR ist die Standardquelle. APS wird nur verwendet, wenn `patients.provider = "aps"` ausdrücklich gesetzt ist; es gibt keinen automatischen Rückfall.

## Update auf 1.8.3

Das [Paket mit Prüfsumme](https://github.com/thomaskien/kienzlefon-t2med/releases/tag/v1.8.3) im Universalinstaller auswählen oder im entpackten Verzeichnis `t2med` den Befehl `sudo bash installer/install.sh --update` ausführen. Die bestehende Control-v2-Kopplung und die GDT-Ziele des eigenständigen Monitors bleiben erhalten. Von 1.8.2 ist das Update direkt möglich.

Für den **Aktenaufruf aus der Praxis-App** die Middleware und eine App mit Unterstützung für [`selected_extension`](TELEFONIE-3.2-APP.md#aktenaufruf-mit-der-gewählten-nebenstelle) zusammen aktualisieren. Die App 3.9.9 unterstützt diesen Modus noch nicht. Eine separate GDT-Zuordnung in der App oder im Middleware-Installer entfällt.

1. In der Praxis-App das eigene Telefon wählen, zum Beispiel 300.
2. Einen passenden Patiententreffer anklicken. Erst jetzt legt die Middleware bei Bedarf den Unterordner `300` im GDT-Stammordner an und schreibt `AUFRUFi.gdt`.
3. In T2med prüfen, dass das GDT-Gerät am betreffenden Rechner diesen Unterordner überwacht. Bei einem Telefonwechsel ändert sich das Ziel für den nächsten Aktenaufruf.

## Update auf 1.8.2

**Die Middleware lässt sich direkt von 1.5.8 oder 1.8.1 aktualisieren.** [Paket und Prüfsumme für 1.8.2](https://github.com/thomaskien/kienzlefon-t2med/releases/tag/v1.8.2) herunterladen und im Universalinstaller auswählen. Beim direkten Aufruf im entpackten Verzeichnis `t2med` den Befehl `sudo bash installer/install.sh --update` verwenden. Die bestehende Control-v2-Kopplung und die GDT-Ziele bleiben erhalten.

**Wer Normal und ROT aus der Praxis-App schaltet**, sollte vor dem ersten Update prüfen, ob alle drei kompatiblen Pakete vorliegen. Die Schaltung bleibt bei gemischten Ständen gesperrt. Die persönliche Telefonwahl ist davon unabhängig. Für den gemeinsamen Umstieg gilt folgende Reihenfolge.

1. Kienzlefon auf mindestens 3.2.3 aktualisieren. Im Fon-Webadmin unter **T2med · Control v2** das Dienstrecht für Rufgruppen und die zentrale Fernsteuerung prüfen. Wer bisher eine AMI-Anbindung verwendet, lässt diese bis zur bestätigten Übernahme aktiv.
2. Die Middleware wie oben beschrieben auf 1.8.2 aktualisieren. Bei einer bisherigen AMI-Anbindung anschließend [Control v2 einrichten](#control-v2-einrichten-und-prüfen).
3. Die Praxis-App für [Rufgruppen pro Installation](TELEFONIE-STEUERUNG.md) auf mindestens 3.9.9 aktualisieren.
4. In der Praxis-App Normal und ROT ohne eigene Telefonwahl prüfen. Für den Telefonietest ein Telefon auswählen und einen Testanruf durchführen. Alte Zugänge erst nach erfolgreicher Prüfung im Fon-Webadmin stilllegen.

**Geänderte Berechtigung** · Die alten Bedienerlisten entfallen. Bei erteiltem Dienstrecht `routing` dürfen alle angemeldeten App-Nutzer im von der Anlage erlaubten Umfang schalten. Dies gilt auch für früher leere oder eingeschränkte Listen. Ohne Dienstrecht bleibt die Schaltung gesperrt.

## Freie Telefonwahl mit Kienzlefon 3.2

Für die freie Telefonwahl mindestens [Kienzlefon 3.2.2](https://github.com/thomaskien/kienzlefon/releases/tag/v3.2.2) mit T2med-Anbindung und eine [kompatible Praxis-App](TELEFONIE-3.2-APP.md) verwenden. Bei getrennten Rechnern prüft die Middleware die Verbindung zu Fon über das Netzwerk.

**Neue Verbindung**
Im Fon-Webadmin die App-Telefonie für aktuelle und künftige Nebenstellen freigeben. Bind-IP, Quell-IP, Ziel und gegebenenfalls Zertifikat wie unten beschrieben prüfen. Eine neue Kopplung fordert immer den Verzeichnismodus an. Das GDT-Menü darf leer bleiben. Für [Normal und ROT](TELEFONIE-STEUERUNG.md) das Dienstrecht `routing` und die Fernsteuerung in Fon prüfen. Neue Telefone ausschließlich in Fon anlegen.

**Vorhandener Control-v2-Zugang**

Ist die freie Telefonwahl bereits aktiv, bleiben Dienstzugang und Schlüssel erhalten. Eine erneute Kopplung entfällt.

Bei alten Telefonzuordnungen zuerst Fon und anschließend die Middleware auf den jeweiligen aktuellen Stand bringen. In Fon die App-Telefonie für die betreffende Installation erlauben und speichern. In der Middleware `--konfigurieren` und Menüpunkt **4** wählen. Die Middleware prüft den bisherigen Zugang, das Verzeichnis und den Status einer Nebenstelle, ohne ein Gespräch auszulösen. Bei freier Anlage innerhalb von fünf Minuten bestätigen. Bei Ablehnung bleibt der Dienstzugang erhalten und die Telefonaktionen bleiben gesperrt. Bei Antwortverlust liest der Installer den wirksamen Modus erneut. Falls der Status unklar bleibt, die Verbindung prüfen und den Menüpunkt erneut aufrufen. Ein automatischer Rückwechsel ist ausgeschlossen.

Zur Diagnose zeigt `GET /control/v2/connection` den Stand der Umstellung. Bei `phone_access.mode = "legacy"` steht der Wechsel noch aus.

Beim [App-Aktenaufruf im Modus `selected_extension`](TELEFONIE-3.2-APP.md#aktenaufruf-mit-der-gewählten-nebenstelle) genügt das persönlich gewählte Telefon. Das GDT-Menü des Installers kann dafür leer bleiben. Der eigenständige Monitor verwendet weiter seine konfigurierten Ziele.

**Vorhandene Socket- oder AMI-Kopplung**
Einen eigenen Control-v2-Zugang mit Einmalcode vorbereiten und die neue Betriebsart auswählen. Den Altzugang wie unten beschrieben erst nach erfolgreicher Übernahme gesondert in Fon stilllegen.

## Control v2 einrichten und prüfen

Für eine eigenständige Einrichtung mit Fon im Installer **7** wählen oder `sudo bash installer/install.sh --control-v2` aufrufen. Bei gemeinsamer Neuinstallation mit lokaler Praxis-App verwendet der Installer Control v2 auch bei entfernter Anlage. Die Praxis-App spricht ausschließlich mit der Middleware.

**Verbindung einrichten**

1. In Kienzlefon im Menü `--konfigurieren` unter **T2med Control v2** die private Bind-IP inklusive möglicher VPN-Adresse, den Port und die erlaubte Quell-IP der Middleware wählen. Wenn der bisherige HTTP-Dienst lokal Port 8767 belegt, für TLS eine andere Adresse oder einen freien Port wie 8768 verwenden. Im Fon-Webadmin **Übersicht → T2med · Control v2** öffnen. Erst nach dem Speichern der Netzwerkbindung erscheint **Neue Middleware verbinden**. Dort die Rechte wählen, App-Telefonie erlauben und **Einmalcode erzeugen** drücken. Der Code ist zehn Minuten gültig.
2. In der Middleware die lokale Bind-IP für den App-Dienst auf Port 8766 festlegen. Diese Adresse muss für die App erreichbar sein. Bei einem entfernten App-Server dessen Quell-IP über `--app-source-ip` freigeben. Die Adresse für die App und die Verbindung zur Anlage werden getrennt verwaltet.
3. Das Ziel von Fon eingeben, etwa `https://10.10.0.5:8767`. Für die ausgehende Verbindung eine lokale Quell-IP wählen oder mit `auto` die Routenauswahl des Systems nutzen. Die am Fon-Server sichtbare Quell-IP muss freigegeben sein. Der SHA-256-Fingerabdruck aus dem Fon-Webadmin besteht aus 64 kleinen Hexzeichen. Bei TLS prüft die Middleware das vollständige Zertifikat vor dem ersten HTTP-Aufruf. HTTP ist ausschließlich auf Loopback zulässig.
4. Den Einmalcode verdeckt eingeben. Die Middleware speichert ihr zufälliges Diensttoken vor dem Einlösen dauerhaft in `/etc/kienzlefon-t2med/fon.token` mit Modus 0600. Fon bekommt bei der Kopplung dessen Hash. Bei Antwortverlust die Einrichtung wiederholen. Die Middleware prüft den bestehenden Zugang zuerst. Schlüssel und Codes gehören weder in URLs noch in Befehlsargumente oder in die App.
5. Die Anlagenkennung, Installationskennung, wirksamen Telefonrechte und das Dienstrecht für Rufgruppen prüfen. Nach Freigabe bietet die App alle aktuellen Nebenstellen an. Jede Person wählt ihr Telefon selbst.

**Prüfen und umstellen**

Der Installer prüft Verzeichnis, bei erteiltem Leserecht und vorhandenen Telefonen den Status einer Nebenstelle, aktivierte Zähler, Rufgruppen, Statistik und die Belegung einschließlich Fax über denselben Dienst. Bei unklarer Belegung oder aktiven Kanälen wartet die Aktualisierung auf einen erneuten Aufruf. Ein bewusst pausierter Dienst bleibt pausiert. Alte Zugänge erst nach erfolgreicher Prüfung des laufenden Dienstes und einem Funktionstest im Fon-Webadmin stilllegen. Für die Stilllegung müssen alle erfolgreichen Proben innerhalb der letzten fünf Minuten mit gleicher Bindung, Revision und Anlagenlaufzeit vorliegen. Bei Bedarf die Prüfung erneut ausführen und im Fon-Webadmin **Zugänge aktualisieren** wählen.

```sh
sudo runuser -u kienzlefon-t2med -- php /opt/kienzlefon-t2med/bin/check-telephony-control.php --config=/etc/kienzlefon-t2med/config.toml
```

Der Modus `telephony_control.mode = "unified"` verwendet ausschließlich `/control/v2`. Der Installer deaktiviert einen vorhandenen alten Kopplungsdienst beim Update. Alte Schlüsseldateien bleiben unangetastet und vermitteln keinen Telefonzugriff. Ohne gültigen Zugang bleiben die Telefonaktionen gesperrt. Zum Ändern der Bindung, zum Abgleich eines neuen Zertifikats oder zur erneuten Freigabe nach Verlust des Dienstschlüssels in `--konfigurieren` erneut **4** wählen. Bestehende Statistikdateien bleiben erhalten. Fon liefert seinen aktuellen Berliner Tagesstand einschließlich möglicher Erfassungslücken. Ein angebrochener erster Tag ist als Teilzeitraum gekennzeichnet.

## Voraussetzungen

Unterstützt werden Debian 12+, Ubuntu 24.04+ und Raspberry Pi OS Bookworm+ mit systemd, Python 3.11+ und PHP 8.2+. Die mitgelieferten FHIR-Binaries benötigen ein 64-Bit-Linux für amd64 oder arm64. Der Installer ergänzt fehlende APT-/Composer-Pakete. PHP benötigt `json`, `openssl`, `mbstring` und für FHIR `pdo_sqlite`.

Vorab bereitlegen:

- Für Fon ab 3.2 die Angaben aus dem Fon-Webadmin bereithalten. Nur der Altbetrieb benötigt AMI-Host, Port, Benutzer, Secret und TLS-Einstellung.
- Erreichbare Middleware-Adresse, freien HTTP-Port (Standard **8766**) und absoluten GDT-Root. Vorhandene abweichende Ports bleiben bei Updates erhalten.
- Die Fon-Übergabe liefert die Nebenstellen zur Auswahl. Ohne Übergabe lassen sich Nebenstellen im Menü anlegen.
- Die IP-Adresse des T2med-Servers für FHIR. Den kurzlebigen OAuth-Token liefert T2med bei jedem Abgleich.

Im Altbetrieb werden AMI und Dialplan nach dem [Asterisk-Vertrag](AMI_DIALPLAN.md) eingerichtet. Zugangsdaten nie in URLs, Beispieldateien oder Logs übernehmen.

## Installieren

```sh
git clone https://github.com/thomaskien/kienzlefon-t2med.git
cd kienzlefon-t2med
sudo bash installer/install.sh
```

Ohne Argumente öffnet sich das eigene Menü. Die eigenständige Einrichtung kann eine externe Anlage verwenden. Die Auswahl „Mit lokaler Praxis-App installieren“ verbindet die App über die Middleware mit Fon ab 3.2. Auf macOS lassen sich Hilfe, Status und Dry-Run aufrufen. Die eigentliche Systemprüfung und Installation benötigen den Linux-Zielserver.

## Modulschnittstelle 1

Ab Version 1.6.1 beschreibt [modul.json](../modul.json) das Modul `t2med`. Der Universalinstaller ab 1.13 startet den gleichen Einstieg wie der Einzelbetrieb. Alle Pfade werden vom Einstieg aus aufgelöst.

| Argumente für `sudo bash installer/install.sh` | Wirkung |
|---|---|
| keine | Eigenständiges Menü für Einrichtung und Pflege |
| `--status` | Ein JSON-Objekt auf stdout, keine Systemänderung. Ohne Installation ist `version` null und `funktionen` leer. |
| `--pruefen` | Prüft Dateiliste, Manifest, vier Linux-Binaries, Plattform, Bestand und gegebenenfalls den Installationsplan. |
| `--installieren --with-app-telephony` | Erstinstallation für die Praxis-App. Hält bei vorhandenem Bestand an. |
| `--update` | Softwaretausch ohne Rollenargumente. Erhält Rollen, Samba, vorhandene Schlüssel und Dienstzustand. Erhält den jeweiligen Verbindungsmodus und die Bind-Adressen. |
| `--konfigurieren` | Fachmenü der installierten Version für Einstellungen, App-Kopplung oder AMI-Übernahme. `--with-app-telephony` wählt die App-Anbindung direkt. |

Bei gemeinsamer Neuinstallation mit lokaler Praxis-App und lokalem Fon prüft der Installer Fon ab 3.2. Die niedrigeren Versionsgrenzen im Manifest erhalten die Kompatibilität für Bestandsupdates und ältere Zähleranbindungen. Für die App-Telefonie prüft der Installer die Unterstützung der persönlichen Telefonwahl im lokalen App-Proxy.

Der absolute Pfad in `KIENZLE_PLAN` wird nur gelesen. Die erste Prüfung lässt App und Fon aus früheren Schritten des Plans zu. Vor dem eigenen Schritt prüft der Installer den dann tatsächlich vorliegenden Bestand. Im neuen Modus prüft er über `/control/v2/occupancy` alle aktiven Kanäle. Im Altbetrieb fragt er lokal Asterisk auch bei pausierten Diensten nach aktiven Kanälen einschließlich Fax. Bei entfernter Altanlage prüft er über AMI die Kanäle oder über Control v2 die für den Dienst sichtbaren Gespräche. Ein Arbeitsplatzverlust oder Wechsel der App-Quelle erfordert eine Bestätigung. Enter, Nein oder Eingabeende brechen die Umstellung ab.

Der Installer prüft Programm und Konfiguration vor dem Start. Er kontrolliert die aktive Version über `/healthz`, im Altbetrieb AMI, gegebenenfalls APS, die eingerichteten Control-Zugänge und den Status der freien Telefonwahl. Bei lokaler App kommen PHP-Proxy und getrennte Zugänge für Aktenabfrage und Telefonie hinzu. Bei einem pausierten Dienst entfallen die laufzeitabhängigen HTTP- und Proxyprüfungen bis zum manuellen Start. Der erste FHIR-Abgleich mit einem kurzlebigen Token muss in T2med ausgelöst werden.

Nach den lokalen Dienstprüfungen ersetzt der Installer `/var/lib/kienzle/t2med.json` atomar mit Modus 0600. Die Datei enthält ausschließlich Modul, Version, Funktionsschalter und Versionsregeln. Die Bestandsabfrage liest die installierte Version, die verwaltete Installation und die Konfiguration. Auch ältere Installationen ohne Statusdatei werden erkannt. `app_anbindung` bezeichnet den eingerichteten App-Dienstzugang. Eine Dienstpause ändert diese Rolle nicht.

### Unterbrechung und Rückgabewerte

Bei einem Fehler stellt der Installer den bisherigen Programmstand, die gesicherten Konfigurationen und die betroffenen Dienstzustände wieder her. Nach einem harten Abbruch den Installer aus demselben entpackten Modul erneut als root starten. Bei ausstehender Wiederherstellung bleiben die lesenden Aufrufe gesperrt und melden Code 6. Nach erfolgreicher Rücknahme den Schritt erneut ausführen. Die privaten Sicherungen unter `/var/lib/kienzle/.t2med-install` und `/opt/.kienzlefon-t2med.previous` bis zur Klärung unverändert lassen. Die Rücknahme entfernt keine neu installierten Systempakete, angelegten Dienstkonten oder Datenverzeichnisse.

| Code | Bedeutung |
|---|---|
| 0 | Erfolgreich |
| 1 | Allgemeiner Fehler |
| 2 | Abbruch durch den Benutzer |
| 3 | Fehlende Voraussetzung oder unklarer Bestand |
| 4 | Vorübergehend belegt oder Kanalstatus unklar |
| 5 | Vorheriger Stand wiederhergestellt |
| 6 | Offene oder fehlgeschlagene Wiederherstellung. Bei wiederholtem Fehler manuell prüfen. |


### Optionale dritte Komponente des Kombi-Installers

Ein Aufrufer kann die T2med-Middleware auf dem Fon-Server oder auf einem separaten Linux-Rechner einrichten. Ein Release- und ein unveröffentlichter Entwicklungsstand verwenden denselben lokalen Quellbaum. Das Paket auf macOS oder Linux im Wurzelverzeichnis des gewünschten Stands bauen. Das Ausgabeverzeichnis muss existieren.

```sh
bash scripts/pack.sh --output /absoluter/pfad/t2med-1.8.3.tar.gz
```

Die Dateiliste in `installer/package-files.sh` bestimmt den Paketinhalt. Neue Programmdateien dort ergänzen. Der Bau übernimmt den aktuellen Dateiinhalt einschließlich uncommitteter Änderungen. Der Kombi-Installer erwartet in `libexec/SHA256SUMS` ausschließlich die beiden Importer. Der Paketbau und der Middleware-Installer prüfen zusätzlich beide Connect-Programme gegen `libexec/SHA256SUMS.connect`. Auf dem Zielrechner in ein neues Verzeichnis entpacken und den Inhalt prüfen.

```sh
tar -xzf /absoluter/pfad/t2med-1.8.3.tar.gz
cd t2med
bash installer/install.sh --dry-run
```

Der Dry-Run prüft die Paketbestandteile. Paketbau und Installer benötigen Python ab 3.11.

### AMI-Export für den eigenständigen Monitor

Diese Anleitung betrifft ausschließlich den eigenständigen AMI-Betrieb. Enthält der Export einen Abschnitt `[call_control]`, lehnt der Installer den AMI-Import ab. Dann den Dienstzugang über Control v2 einrichten.

Das Fon-Setup erzeugt bei aktiviertem AMI-Zugang eine geschützte TOML-Datei mit `schema_version = 1`. Mit `--dry-run --ami-connection-file DATEI` lässt sich auch diese Datei vorab prüfen.

**Auf dem Fon-Server** liest der Installer den lokalen Export direkt.

```sh
sudo bash installer/install.sh --ami-connection-file /etc/kienzlefon/middleware-connection.toml
```

**Auf einem separaten Linux-Rechner** im Fon-Setup dessen Quelladresse bzw. VPN-Freigabe und eine von dort erreichbare AMI-Zieladresse einrichten. Den Export über einen geschützten Kanal, etwa SSH, in ein privates Verzeichnis auf dem Middleware-Rechner übertragen. Die Kopie nur für ihren Eigentümer lesbar bereitstellen, üblicherweise mit Modus `0600`.

```sh
sudo bash installer/install.sh --ami-connection-file /geschuetzter/pfad/uebergabe.toml
```

Der Installer übernimmt `ami.host`, `ami.port`, `ami.username`, `ami.secret` und TCP/TLS aus `ami.transport`. Er erwartet aktivierte AMI-Ereignisse (`events = "on"`). Die Quellfreigabe `allowed_source_ip` kann auch `"*"` sein.

Das Menü für GDT-Ziele führt die Nummern aus `click_to_dial.extensions` und `transfer.extensions` jeweils einmal auf. Neue Nebenstellen starten als **inaktiv**. Zeigt das Menü etwa `2) 202 [inaktiv]`, aktiviert die Eingabe `2` diesen Platz. Mehrere Menünummern lassen sich gemeinsam eingeben, etwa `1 2 4`. Das Menü zeigt danach den neuen Zustand. Mit Enter oder `0` die Auswahl übernehmen. Bei `--reconfigure` erscheinen auch die früher deaktivierten Nummern. Bestehende GDT-Dateien bleiben auf der Platte. Die Wahl- und Vermittlungsrechte verwaltet die Fon-Anlage.

Wichtige Pfade:

| Inhalt | Pfad |
| --- | --- |
| Anwendung | `/opt/kienzlefon-t2med` |
| FHIR-Transport mit Kienzlefon-API-Key | `/opt/kienzlefon-t2med/libexec/kienzlefon-connect` |
| FHIR-Import-Binary | `/opt/kienzlefon-t2med/libexec/fhir-importer` |
| Konfiguration | `/etc/kienzlefon-t2med/config.toml` (`0640`) |
| FHIR-Daten und Status | `/var/lib/kienzlefon-t2med` (`0700`, Dateien `0600`) |
| GDT-Root (Beispiel) | `/srv/kienzlefon-GDT` |
| systemd-Dienst | `kienzlefon-t2med.service` |

Der Dienst läuft unprivilegiert und schreibt in das private Datenverzeichnis und den konfigurierten GDT-Root. Das Schema steht in [config.example.toml](../config.example.toml). Nach der Installation den [T2med-FHIR-Aufruf](FHIR.md#aufruf-in-t2med-einrichten) anlegen und erstmals ausführen.

## Update und Neukonfiguration

```sh
git pull --ff-only
sudo bash installer/install.sh --update
```

`--keep-config` übernimmt eine vorhandene Konfiguration ohne Nachfrage. Für bewusste Änderungen an Verbindungen oder Arbeitsplätzen:

```sh
sudo bash installer/install.sh --reconfigure
```

Das Menü unterscheidet Softwareupdate und Konfiguration. Eine allein vorhandene `config.json` wird validiert und nach TOML migriert; die JSON-Datei bleibt als Altbestand erhalten. Sind beide vorhanden, hat TOML Vorrang. Bei einem Installationsfehler werden bekannte vorherige App-, TOML-, Unit- und Samba-Dateien wiederhergestellt; neu installierte Pakete, Dienstbenutzer und sichere leere Verzeichnisse werden nicht automatisch entfernt.

Beim Update aus einem Paket den Installer aus dem frisch entpackten `t2med/` starten. `--keep-config` erhält vorhandenes TOML bytegleich. Ein expliziter Import ersetzt nur die fünf exportierten AMI-Werte, auch ohne Terminal. Nach einer Secret-Rotation dafür den aktuellen Export bzw. eine neue geschützte Kopie verwenden. Für weitere Änderungen im selben Lauf `--reconfigure` mit `--ami-connection-file` kombinieren. Der Installer lehnt die Kombination aus `--keep-config` und Import sowie ungültige oder deaktivierte Übergaben vor Dienst- und Konfigurationsänderungen ab.

## Samba und GDT

Der Installer richtet die Gastfreigabe `kienzlefon-GDT` ein. Ein vorhandener Samba-Server benötigt `map to guest = Bad User` und die Standalone-Rolle. Bei `server role = auto` muss der erfolgreiche Aufruf `testparm -s /etc/samba/smb.conf` auf stderr eindeutig `Server role: ROLE_STANDALONE` melden. Eine ausdrücklich konfigurierte Rolle `standalone server` wird weiterhin akzeptiert.

Auf einer kompatiblen Kienzlefax-Installation ergänzt der Installer das Include `/etc/samba/kienzlefon-t2med.conf`. Die automatische Rollenwahl und die vorhandenen Fax-Freigaben bleiben erhalten. Bei einer Domänenrolle, fehlender oder widersprüchlicher Bestätigung für `auto` oder einer Kollision mit der GDT-Freigabe bzw. dem Include bricht die Vorprüfung vor Samba-Änderungen ab. Für eine selbst verwaltete Freigabe den Installer mit `--skip-samba` aufrufen.

```sh
sudo bash installer/install.sh --skip-samba
```

Dann muss jedes Client-Unterverzeichnis extern bereitstehen; SMB-Gäste müssen `AUFRUFi.gdt` lesen und löschen können, der Dienstbenutzer muss sie schreiben können.

### GDT-Vorlage in T2med importieren

**[GDT-Vorlage „Telefonaufruf“ herunterladen](https://raw.githubusercontent.com/thomaskien/kienzlefon-t2med/main/docs/templates/GDTGeraet_Telefonaufruf_Konfiguration.json)** · [Datei im Repository](templates/GDTGeraet_Telefonaufruf_Konfiguration.json)

1. JSON-Datei herunterladen und in T2med unter **Hauptmenü → Geräte → Geräte verwalten** importieren. Der Import steht seit T2med 26.1 zur Verfügung ([Versionshinweise](https://hilfe.t2med.de/blog/Version%2026.1/)).
2. Beim Gerät **Telefonaufruf** Import-/Exportverzeichnis, Stationszuordnung und Programm für den jeweiligen Arbeitsplatz anpassen. `/Volumes/kienzlefon-GDT/mac` und TextEdit sind nur macOS-Beispiele.
3. Die Kalenderanbindung auf die Importdatei des Arbeitsplatzes setzen, etwa `\\middleware-server\kienzlefon-GDT\202\AUFRUFi.gdt` unter Windows.
4. Einen freigegebenen Testpatienten öffnen und prüfen, ob die Akte am richtigen Arbeitsplatz erscheint.

`gdtId`/Absender ist `AUFRUF`, der T2med-Absender/Empfänger `T2MED_PX`, die Importdatei `AUFRUFi.gdt`. Die Middleware schreibt nur eine echte Patientennummer in den GDT-Satz; eine FHIR-ID wird nicht ersatzweise verwendet. Ein neuer Aufruf ersetzt eine noch nicht importierte Datei desselben Arbeitsplatzes atomar.

Bei `gdt_mode="selected_extension"` bestimmt das in der Praxis-App gewählte Telefon den Unterordner. Die Middleware legt ihn beim ersten gültigen Aktenaufruf an. Bei 201 ist das `201/AUFRUFi.gdt`, bei der externen 300 ist es `300/AUFRUFi.gdt`. Führende Nullen bleiben erhalten. T2med muss das passende Verzeichnis überwachen. Die App ändert die Einstellungen in T2med nicht. Im eigenständigen Anrufmonitor gelten weiterhin die konfigurierten Verzeichnisse.

## Telefonie-App und Netzwerk

Im eigenständigen AMI-Betrieb bietet das Webmenü **Telefonie-App einrichten** die Befehle für Windows, macOS und Linux. Die lokalen Installer registrieren `tel:` und `callto:` sowie den Kompakt-Launcher im Benutzerprofil; Details stehen unter [Desktop-Clients](CLIENTS.md).

Nur benötigte LAN-Verbindungen freigeben: Middleware laut `http.listen`, SMB TCP 445 und AMI laut Konfiguration. Middleware und AMI nicht ins Internet exponieren. Die Web/API-Anwendung hat keinen Benutzerlogin; `allowed_hosts`, `allowed_networks`, Same-Origin-Prüfung und flüchtiges Bootstrap-Token ersetzen keine Netztrennung.

## Optionaler APS-Altbetrieb

Mit `patients.provider = "aps"` fragt der Installer APS-Host, Port, Benutzer und Passwort ab. Der übliche Port ist `16567`, ein leeres Passwort ist zulässig. FHIR und APS verwenden HTTPS. Bei der Erstinstallation ist die Prüfung des Serverzertifikats standardmäßig aus. Mit **j** lässt sie sich aktivieren, wahlweise mit der System-CA oder einer eigenen CA-Datei. Updates übernehmen die bisherige Einstellung. Mit bekannter Rufnummer prüfen, ob das APS-Konto die nötigen Patienten sehen darf.

## Betrieb und Diagnose

```sh
sudo -u kienzlefon-t2med php /opt/kienzlefon-t2med/bin/server.php --config=/etc/kienzlefon-t2med/config.toml --check-config
sudo -u kienzlefon-t2med php -d pcre.jit=0 /opt/kienzlefon-t2med/bin/check-connections.php --config=/etc/kienzlefon-t2med/config.toml
systemctl status kienzlefon-t2med.service
journalctl -u kienzlefon-t2med.service -b -n 100 --no-pager -o cat
```

Im FHIR-Modus prüft `check-connections.php` AMI und den gespeicherten Bestand; den FHIR-Zugang prüft nur ein regulärer Abgleich aus T2med.

| Beobachtung | Prüfen |
| --- | --- |
| `Address already in use` | Freien Listen-Port sowie `http.public_url` und lokale Clients passend konfigurieren. |
| `Unbekannter Hostname` | Geöffnete Adresse gegen `http.allowed_hosts` und `http.public_url` prüfen. |
| Patientensuche leer/alt | Letzten FHIR-Status und erfolgreichen vollständigen Abgleich prüfen; ein fehlgeschlagener Import lässt den vorherigen Bestand aktiv. |
| AMI-Anmeldung fehlgeschlagen | Benutzer, Secret und IP-ACL am Asterisk-Server prüfen. |
| Warteschlange fehlt | AMI-Verbindung, Queue-Name und Berechtigungen nach [Asterisk-Vertrag](AMI_DIALPLAN.md) prüfen. |
| GDT übergeben, Akte bleibt zu | Arbeitsplatz, SMB-Pfad und T2med-Kalenderanbindung prüfen; die Webmeldung bestätigt nur die Dateiübergabe. |

## Nebenstellenanzeige der Kienzlefon-App

Das Setup richtet einen lokalen App-Zugang ein und prüft eine bereits installierte Praxis-App über ihren eigenen PHP-Proxy. Eine ausdrücklich gewählte andere Telefoniequelle bleibt bei Updates ausgewählt. `--with-app-telephony` wählt die lokale Middleware auch dann ausdrücklich aus. Neue Dienstschlüssel werden pro Installation erzeugt. Bei einem erneuten Lauf bleibt der vorhandene Schlüssel gültig.

### Vollinstallation und Reparatur auf dem Fon-Server

Bei der gemeinsamen Ersteinrichtung bereitet Fon mit `--mit-t2med` den Control-v2-Dienst vor. Nach der Installation der Praxis-App ruft der Universalinstaller die Middleware mit `--installieren --with-app-telephony` auf. Zum Nachrüsten oder Reparieren auf der installierten Paketversion den folgenden Aufruf verwenden.

```sh
sudo bash installer/install.sh --konfigurieren --with-app-telephony
```

Die Middleware verwendet die von Fon bestätigte Anlagen- und Installationskennung. Der Einmalcode ist nur für die erste Verbindung oder eine ausdrücklich gewählte Reparatur erforderlich. Das Einrichten von GDT-Zielen und das Anlegen neuer Nebenstellen erfordern keine erneute Kopplung. Der dauerhafte Zugang liegt ausschließlich auf dem Middleware-Server.

Für eine App auf einem anderen Rechner beim Middleware-Setup `--app-source-ip <private-IP-des-App-Servers>` verwenden. Der konfigurierte HTTP-Listener, seine erlaubten Hosts und das Praxisnetz/VPN müssen vom App-Server aus erreichbar sein. Dem dortigen App-Installer die private Basis-URL und den Wert der in `app_access.token_file` bezeichneten Schlüsseldatei über den geschützten Administrationsweg bereitstellen. Der App-Installer akzeptiert den Schlüssel über eine verdeckte Eingabe oder `--token-file`. Rufgruppenrechte gelten für die gesamte gekoppelte Installation. Bisherige Listen schränken dieses Recht nach dem Update nicht mehr ein.
