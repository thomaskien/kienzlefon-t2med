# Persönliche Telefonwahl mit Kienzlefon 3.2 und Middleware 1.8.1

## Einrichtung und Zuständigkeit

Die App spricht ausschließlich mit der Middleware. Die Middleware nutzt den bestehenden Dienstzugang zu Fon. Im Betriebsmodus `phone_access.mode = "directory"` ist `extension` die einzige fachliche Telefonkennung. Sie ist immer ein String, auch bei führenden Nullen. Die Nummer wird weder aus GDT noch aus einer Liste von PCs abgeleitet. Das Mobilziel einer externen Nebenstelle bleibt in Fon.

Der App-Server authentifiziert seine Benutzer und prüft bei Änderungen den CSRF-Schutz. Er hält die Auswahl je Anlage und Benutzer serverseitig. Der Browser darf die gewünschte Nummer senden. Aus dem Browser übernommene Benutzerkennungen, Sitzungswerte, PBX-Header, freie Bearbeiternamen und URL-Parameter sind kein Identitätsnachweis. Der Proxy setzt alle folgenden Header selbst und verwirft entsprechende eingehende Header.

| Header zwischen Proxy und Middleware | Inhalt |
| --- | --- |
| `Authorization` | Vorhandener Bearer für den jeweiligen Dienst. Für die folgenden Praxis-POSTs bleibt es die bisherige Datei mit Endung `.workplace`. |
| `X-Kienzlefon-Pbx-Id` | Fest konfigurierte Anlagenkennung |
| `X-Kienzlefon-User` | 64 kleine Hexzeichen, z. B. HMAC-SHA-256 über die feste Anlagenkennung und eindeutige authentifizierte Konto-ID mit einem privaten Schlüssel des Proxys |
| `X-Kienzlefon-Selection` | Vom Proxy geschützter Wert aus der bestätigten Wahl. Nur bei Zugriffen auf die aktuelle Wahl mitgeben. |
| `X-Kienzlefon-GDT-Extension` | Optional. Die über T2med am jeweiligen Rechner gewählte Nebenstelle. Nur für GDT. |

Benutzerkennung und Auswahl gehören weder in URLs noch in Browserantworten oder Logs. Die Middleware generiert die eigene Fon-Sitzung selbst. Fon-Sitzung, Instanzkennung, Revision und Anlagenzugang werden dem App-Proxy für die Telefonsteuerung nicht übergeben. Zwischen Rechnern ein geschütztes Netz oder VPN verwenden.

## Ablauf

1. Wie bisher `GET /api/v1/telephony/overview` mit dem Basis-Bearer lesen. Die öffentliche Nebenstellennummer steht weiterhin in `extensions[].id`. Alle aktuellen Einträge im neuen Modus zur Auswahl anbieten. Ein belegtes Telefon bleibt auswählbar. Bei fehlendem Verzeichnis keine freie Leitung vortäuschen.
2. Unter `/api/v1/practice/` per POST mit JSON arbeiten. `capabilities` mit `{"abfrage":"telefonie"}` funktioniert ohne Auswahl und für die Dienstprüfung auch ohne Benutzer. Erst bei `call_control_version: 2` und `phone_selection: "directory"` diesen Vertrag verwenden. Die Middleware meldet diese Schnittstelle auch ohne aktive Telefonrechte. Nur bei aktuellem Verzeichnis und wirksamem Leserecht eine Auswahl anbieten. Bei fehlender Freigabe oder Störung bleiben Telefonaktionen gesperrt. Keine Ersatzwahl und kein Rückfall auf Arbeitsplatz oder AMI.

3. Bei bewusster Wahl `select-phone` mit `{"extension":"300"}` sowie PBX und Benutzer senden. Ein positives Ergebnis folgt erst nach Prüfung der eigenen Nebenstelle im aktuellen Fon-Status. Bei Erfolg ersetzt die Wahl die bisherige Sitzung des Benutzers auf dieser Anlage. Der Proxy speichert Nummer und `selection` zusammen. Eine zweite Anmeldung desselben Benutzers darf die bisherige Wahl nur bewusst ersetzen.
4. Zum Wiederanbinden die gespeicherte Auswahl mit Header und `capabilities` sowie `{"abfrage":"telefonie","extension":"300"}` prüfen. Bei Unterbrechungen den Wert behalten. Einen neuen `select-phone`-Aufruf nur für eine bewusste Auswahl senden. Bei Abwahl `release-phone` mit Nummer und gültiger Auswahl senden. Ein anderer Benutzer darf die alte Auswahl auch am selben Gerät nicht übernehmen.
5. Laufende Aufträge nur im Kontext der tatsächlichen Wahl anzeigen. Veraltete Antworten nach einem Wechsel verwerfen. Historie nach Anlage, Benutzer und Wahl trennen. Bei einer entfernten oder neu angelegten Instanz die alte Zuordnung und offene Aktionen verwerfen. Den Browserstatus bei fehlender Berechtigung oder geänderter Anlagenlaufzeit löschen.

Beispiel einer erfolgreichen Wahl. Der Wert von `selection` ist hier ein Platzhalter für 64 kleine Hexzeichen.

```json
{
  "call_control_version": 2, "phone_selection": "directory",
  "permissions": ["dial", "read", "transfer"],
  "directory_available": true, "extension": "300", "phone_bound": true,
  "desk_available": true, "reason_code": null,
  "gdt_available": false, "gdt_reason_code": "gdt_unassigned",
  "selection": "<nur im Proxy speichern>"
}
```

Die Antwort von `capabilities` enthält dieselben Statusfelder ohne `selection`. Ohne Wahl ist `extension` null. Gründe sind `phone_unselected`, `phone_forbidden` oder `directory_unavailable`. Nur bestätigte Rechte und Aktionen anzeigen.

| Praxis-POST | JSON-Felder |
| --- | --- |
| `desk` | `extension` |
| `dial` | `extension`, `request_id`, `target_type`, `target` |
| `transfer` | Wie Wahl, dazu `call_id`, `mode` gleich `blind` oder `attended` |
| `complete`, `cancel` | `extension`, neue `request_id`, ursprüngliche `transfer_id` |
| `request` | `extension`, bisherige `request_id` |
| `patient` | `number`, `patient_number` als Ganzzahl, `request_id`. PBX, Benutzer und GDT-Header genügen. |
| `lookup` | Bisherige Patientensuche mit eigenem `.lookup`-Bearer bleibt erhalten. |

In diesen Telefonaufträgen entfallen `client_id`, `source_extension` und `X-Kienzlefon-Workplace`. Von 201 zur 300 gelten `extension="201"`, `target_type="internal"`, `target="300"`. Für einen externen Ruf vom Hausbesuch gilt `extension="300"` mit `target_type="external"` und der gewünschten Zielnummer. Ein bewusst extern eingegebenes Mobilziel bleibt eine externe Wahl. Die App ermittelt keine privaten Weiterleitungsziele.

Die Middleware antwortet bei bestätigtem Auftrag mit HTTP 200 und dem projizierten Auftrag einschließlich `extension`, `request_id`, `state`, `call_id` und ggf. `transfer_id`. Eine kleine UUIDv4 pro Auftrag verwenden. Bei Timeout oder `unknown` immer dieselbe ID über `request` abfragen. Keine automatische neue Wahl. `desk` enthält die aktuelle Nummer, `available`, `extensions[].id` mit genau einem passenden `own_phone`, Gespräche mit `allowed_actions`, Ereignisse, `outgoing`, `requests` und `transfers`. Bei Vermittlungen heißt die Quelle `transfer.extension`. Bei Ereignissen bezeichnet `extension` den jeweiligen Gesprächsabschnitt. Die App unterscheidet `accepted`, `connected`, `transferred` und `target_connected`.

## Fehler und unabhängige Rechte

| HTTP und `error.code` | Reaktion |
| --- | --- |
| 400 `invalid_request`, `invalid_target` | Eingabe prüfen. Keine alte Kennung ergänzen. |
| 401 `unauthenticated`, 403 `phone_forbidden` | Zugang oder Freigabe prüfen, Aktionen sperren. |
| 409 `selection_changed`, `phone_removed` | Alte Auswahl verwerfen und neue bewusste Wahl verlangen. |
| 409 `revision_conflict`, `pbx_restarted` | Verzeichnis und Auswahl neu prüfen. Keine Aufträge automatisch wiederholen. |
| 409 `extension_busy`, `call_conflict`, `request_id_conflict` | Status neu laden, keine Ersatzwahl. |
| 404 `request_not_found` | Kein bestätigter eigener Auftrag. Keinen weiteren Ruf starten. |
| 503/504 oder fehlender Status | Anzeige und Aktionen sperren, mit derselben Auswahl neu verbinden. |
| 409 `gdt_unassigned`, `gdt_ambiguous` | Nur Aktenaufruf gesperrt. Telefonie bleibt verfügbar. |

Den bisherigen Basis-Bearer, `/api/v1/extension-routing/workplaces` und die gesondert bestätigte Bedienerkennung ausschließlich für die bisherigen Rufgruppenrechte verwenden. Eine Telefonwahl erteilt keine Schaltrechte. Live-Zähler und Statistik verbleiben in der Übersicht. Bei `rueckruf_tel_grund` bleibt der Auslöser Teil des Textfeldes `grund`.
