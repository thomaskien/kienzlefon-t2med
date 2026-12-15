# Rufgruppen und Anrufzahlen

Wer in der freigegebenen Praxis-App angemeldet ist, kann **Normal** und **ROT** im Umfang der für die Installation erteilten Rechte schalten. Ein eigenes Telefon, ein bestimmter Rechner und ein GDT-Ziel sind dafür unerheblich. Die Nebenstelle im Auftrag ist das Ziel der Änderung.

## Umstieg

Für die Rufgruppenschaltung alle drei kompatiblen Pakete bereithalten. Anschließend zuerst **Fon ab 3.2.3**, danach **Middleware ab 1.8.2** und zuletzt die **App ab 3.9.9** einspielen. Maßgeblich für die neue Schaltung ist die unten beschriebene Zugriffsantwort. Die bestehende Control-v2-Kopplung bleibt erhalten. Bei Mischständen bleibt die Schaltung gesperrt. Die Übersicht und die Telefonie verwenden weiterhin ihre eigenen Schnittstellen.

**Bisherige Einschränkungen auf einzelne Bediener entfallen.** Das vorhandene Dienstrecht `routing` gilt unmittelbar für alle angemeldeten App-Nutzer, auch bei bisher leeren oder eingeschränkten Listen. Für eine Sperre das Recht der Installation in Fon entziehen oder die Fernsteuerung zentral deaktivieren. Die Freigaben pro Nebenstelle, Gruppe und Richtung sowie der Schutz des letzten Mitglieds bleiben wirksam. Die [Installation](INSTALLATION.md) behält die GDT-Ziele bei.

## App-Proxy und Middleware

Der App-Server prüft Anmeldung und CSRF-Schutz. Er verwendet den Basis-Bearer aus der geschützten App-Konfiguration. Die Middleware prüft zusätzlich das Quellnetz. Für Schaltauftrag und Ergebnisabfrage ist `X-Kienzlefon-Pbx-Id` mit der gebundenen Anlagenkennung erforderlich. Beim ersten Lesen der Rechte kann der Proxy die Kennung ermitteln. Eine abweichende Kennung wird immer abgelehnt. Keine Dienstschlüssel im Browser.

| Methode und Pfad | Zweck |
| --- | --- |
| `GET /api/v2/extension-routing/access` | Aktuelle Rechte und Zustand für die Haken |
| `POST /api/v2/extension-routing` | Gewünschte Mitgliedschaft setzen |
| `GET /api/v2/extension-routing/requests/{request_id}` | Ergebnis nach erneuter Rechteprüfung lesen |

Die Zugriffsantwort enthält `schema_version: 2`, `scope: "installation"`, `pbx_id`, `pbx_epoch`, `generated_at`, `granted`, `remote_enabled`, `migration_required: false`, `reason_code`, `routing_control` und `extensions`. Die Installationskennung bleibt zwischen Fon und Middleware. Für die Anzeige gelten `extensions[].id`, `routing.normal`, `routing.specialist` und die jeweilige Richtung in `routing.permissions`. Nur bei erteiltem Recht, aktivierter Fernsteuerung, verfügbarer Gruppe und aktuellem, widerspruchsfreiem Stand schalten. Transportzeit und Alter berücksichtigen. Nach Ablauf von `max_age_ms` den Stand neu lesen.

Die App sendet genau drei Felder als JSON. Nummern bleiben Zeichenketten. Für ROT gilt `specialist`.

```json
{"extension":"300","route":"normal","member":true}
```

Der Dienst liefert `schema_version`, `request` und `error`. Vor dem Anlegen abgewiesene Aufträge haben `request: null`. Häufige Gründe sind `routing_forbidden`, `global_disabled`, `admin_locked` und `last_member`. HTTP 202 mit `accepted`, `applying` oder `unknown` lässt das Ergebnis offen. Erst nach Bestätigung den Zustand neu einlesen. Bei einem Revisionskonflikt ebenfalls die Rechte neu lesen.

## Abgleich mit Fon und Antwortverlust

Die Middleware liest `GET /control/v2/routing/access` vor jedem Auftrag und jeder Ergebnisabfrage. Sie prüft Anlagen- und Installationskennung, Rechte, Zeit und Revision. Die Middleware ergänzt `request_id`, `expected_revision`, `pbx_epoch` und `expires_at` mit einer Frist von 30 Sekunden. Vor dem einmaligen `POST /control/v2/routing/requests` speichert sie den Auftrag im SQLite-Journal. Fon prüft die Änderung vor Ausführung erneut.

- Fehlt die Antwort von Fon, liefert die Middleware `unknown` mit `request.request_id`. Der Proxy fragt nur diese ID ab. Die Middleware kann auch nach Neustart per `GET /control/v2/routing/requests/{request_id}` nachsehen.
- Fehlt schon die Antwort der Middleware und damit die ID, bleibt der Ausgang unklar. Nur den aktuellen Zustand über `access` laden. Keinen weiteren POST automatisch erzeugen.
- Bei Rechteentzug bleiben auch gespeicherte Ergebnisse gesperrt. Das Journal wird nach sieben Tagen bereinigt.

## Anzeige und Zähler

`GET /api/v1/telephony/overview` bleibt eine reine Anzeige ohne Patienten und Gesprächsdaten. Die [bisherige Struktur](telefonie-v1/README.md) beschreibt die Übersicht. Ihre Rechtefelder berechtigen zu keiner Schaltung. Der gemeinsame Monitor zeigt nur bestätigte Zustände. Warten, IVR und AI erscheinen bei fehlender Aktualität als `—`. Eine lückenhafte Tageszahl wird mit `≈` gekennzeichnet.
