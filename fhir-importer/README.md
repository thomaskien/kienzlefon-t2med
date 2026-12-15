# T2med FHIR importer

Der serverseitige Importer liest genau ein JSON-Objekt von stdin und schreibt ausschließlich NDJSON nach stdout. Er fordert jede Seite über `kienzlefon-connect` an. Connect führt den HTTPS-Lesezugriff aus und gibt den Antwortinhalt über stdout zurück. Der Importer verarbeitet die FHIR-Bundles.

## Eingabe

```json
{"base_url":"https://fhir.example.test/fhir","token":"...","context_id":"...","tls_verify":true,"ca_file":"","timeout_seconds":30,"max_pages":1000,"max_patients":1000000}
```

`tls_verify` ist standardmäßig `true`; nur ein explizites `false` schaltet die Zertifikatsprüfung aus. `timeout_seconds` muss zwischen 1 und 120 liegen. Der Wert 0 wählt für Timeout, Seiten und Patienten die oben gezeigten Standardwerte. `context_id` wird validiert, aber nicht als Suchfilter gesendet.

Fortschrittszeilen haben den Typ `progress`. Darauf folgt genau eine `complete`-Zeile, oder bei einem Abbruch genau eine `error`-Zeile mit einem generischen Code. Fehlerausgaben enthalten keine Patientendaten oder Zugangsdaten.

## Build

Im Repository-Wurzelverzeichnis für jede Linux-Zielarchitektur den Importer und den zugehörigen Connector bauen. Der Build benötigt Go und Python 3.9 oder neuer. Die lokale Schlüsseldatei enthält eine einzelne Zeile. Der private Quellteil für Connect und dessen Go-Buildcache liegen während des Builds in einem temporären Verzeichnis mit Zugriff nur für den bauenden Benutzer.

```sh
for arch in amd64 arm64; do
    sh fhir-importer/build.sh "libexec/fhir-importer-linux-$arch" linux "$arch" \
        "libexec/kienzlefon-connect-linux-$arch" < /privater/pfad/API-Key_KIENZLEfon.txt || exit 1
done
(cd libexec && shasum -a 256 fhir-importer-linux-* > SHA256SUMS &&
    shasum -a 256 kienzlefon-connect-linux-* > SHA256SUMS.connect)
```

Der vierte Parameter gibt die Connect-Ausgabedatei an. Ohne diesen Parameter entsteht `kienzlefon-connect` neben dem Importer. Der Installer legt die beiden Programme unter diesen Namen nebeneinander ab.

## Entwicklung

```sh
GOCACHE=/private/tmp/kienzlefon-fhir-go-cache go test ./...
GOCACHE=/private/tmp/kienzlefon-fhir-go-cache go vet ./...
```
