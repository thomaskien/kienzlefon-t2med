#!/bin/sh
set -eu

umask 077
source_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
output=${1:-${OUTPUT:-"$source_dir/fhir-importer"}}
build_os=${2:-${GOOS:-$(go env GOOS)}}
build_arch=${3:-${GOARCH:-$(go env GOARCH)}}
connect_output=${4:-"$(dirname -- "$output")/kienzlefon-connect"}
case "$output" in /*) ;; *) output="$(pwd)/$output";; esac
case "$connect_output" in /*) ;; *) connect_output="$(pwd)/$connect_output";; esac
if [ "$output" = "$connect_output" ]; then
    echo "Importer und Connect benötigen getrennte Ausgabepfade." >&2
    exit 1
fi

work=$(mktemp -d "${TMPDIR:-/tmp}/kienzlefon-connect-build.XXXXXX")
trap 'rm -rf -- "$work"' EXIT
trap 'exit 1' HUP INT TERM
mkdir -p "$work/src/cmd/kienzlefon-connect"
cp "$source_dir/go.mod" "$work/src/"
cp -R "$source_dir/internal" "$work/src/"
cp "$source_dir/cmd/kienzlefon-connect/main.go" "$work/src/cmd/kienzlefon-connect/"
python3 "$source_dir/build_key.py" "$work/src/cmd/kienzlefon-connect/key_generated.go"
export CGO_ENABLED=0 GOOS="$build_os" GOARCH="$build_arch"
(cd "$source_dir" && go build -buildvcs=false -trimpath -ldflags='-s -w' -o "$work/importer" .)
# Keep compiled objects containing key material out of persistent/shared Go caches.
(cd "$work/src" && GOCACHE="$work/cache" go build -buildvcs=false -trimpath -ldflags='-s -w' -o "$work/connect" ./cmd/kienzlefon-connect)
install -m 0755 "$work/connect" "$connect_output"
install -m 0755 "$work/importer" "$output"
