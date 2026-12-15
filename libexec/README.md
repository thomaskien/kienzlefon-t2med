# Werkzeuge für den Telefonbuchimport

Für Linux amd64 und arm64 enthält dieses Verzeichnis jeweils zwei Programme. Der Installer prüft die Importer gegen `SHA256SUMS` und die Connect-Programme gegen `SHA256SUMS.connect`. Er installiert beide Programme für die Architektur des Middleware-Servers.

- `fhir-importer` verarbeitet FHIR-Bundles und liefert Patientendaten an die Middleware.
- `kienzlefon-connect` hält den T2med-API-Key für Kienzlefon und liest die angeforderte Seite über HTTPS. Der Importer startet das Programm aus seinem eigenen Verzeichnis.

[Build-Anleitung für beide Programme](../fhir-importer/README.md)
