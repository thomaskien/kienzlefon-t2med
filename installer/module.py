"""Read-only inventory and checks for Kienzle module interface 1."""
import hashlib
import http.client
import json
import os
import platform
import re
import shutil
import stat
import subprocess
import sys
import tomllib
import time
from pathlib import Path
from urllib.parse import urlsplit

SOURCE = Path(__file__).resolve().parents[1]
APP = Path("/opt/kienzlefon-t2med")
CONFIG = Path("/etc/kienzlefon-t2med")
UNIT = Path("/etc/systemd/system/kienzlefon-t2med.service")
REGISTRY = Path("/var/lib/kienzle")
STATUS = REGISTRY / "t2med.json"
WORK = REGISTRY / ".t2med-install"
OLD = APP.with_name(".kienzlefon-t2med.previous")
HANDOFF = Path("/etc/kienzlefon/middleware-connection.toml")
FON_PYTHON = Path("/opt/kienzlefon/venv/bin/python")
WEB = Path("/var/www/html/telepraxis-telephony.php")
PHONE = Path("/etc/kienzlefon-app/telephony-config.php")
FON, PRACTICE = "kienzlefon", "kienzlefon-app"
REQUIREMENTS = {FON: ">=2.6.10", PRACTICE: ">=3.8.2"}
EMPTY = {"modul": "t2med", "version": None, "funktionen": {}}


class Problem(Exception):
    def __init__(self, message, code=3):
        super().__init__(message)
        self.code = code


def require(condition, message, code=3):
    if not condition:
        raise Problem(message, code)


def regular(path):
    return not path.is_symlink() and path.is_file()


def metadata(path, limit=65536):
    require(regular(path) and path.stat().st_size <= limit, "Ungültige Metadatendatei.")
    data = json.loads(path.read_bytes())
    require(isinstance(data, dict), "JSON-Objekt erwartet.")
    return data


def version(value):
    require(isinstance(value, str) and len(value) <= 96, "Versionsangabe fehlt.")
    match = re.fullmatch(r"(\d+(?:\.\d+){0,3})(?:-([A-Za-z0-9][A-Za-z0-9.-]*))?(?:\+[A-Za-z0-9.-]+)?", value, re.ASCII)
    require(match, "Versionsangabe ist ungültig.")
    parts = tuple(map(int, match[1].split(".")))
    suffix = tuple((1, int(s)) if s.isdigit() else (0, s.lower()) for s in re.findall(r"\d+|\D+", match[2] or ""))
    return parts + (0,) * (4 - len(parts)), not match[2], suffix


def source_version(root):
    path = root / "src/Version.php"
    require(regular(path), "Installierte Version nicht lesbar.")
    values = re.findall(r"^\s*public const CURRENT = '([^']+)';\s*$", path.read_text(), re.M)
    require(len(values) == 1, "Version nicht eindeutig.")
    version(values[0])
    return values[0]


def manifest(root, current=False):
    data = metadata(root / "modul.json")
    require(data.get("modul") == "t2med" and type(data.get("schnittstelle")) is int
            and data["schnittstelle"] == 1 and data.get("installer") == "installer/install.sh"
            and data.get("version") == source_version(root)
            and data.get("funktionen") == ["middleware", "app_anbindung"], "Ungültiges T2med-Manifest oder Versionskonflikt.")
    for key in ("abhaengigkeiten", "kompatibilitaet"):
        rules = data.get(key)
        require(isinstance(rules, dict) and set(rules) <= {FON, PRACTICE, "kienzlefax"}, "Ungültige Modulregeln.")
        for rule in rules.values():
            require(isinstance(rule, str), "Ungültige Versionsregel.")
            for term in rule.split(","):
                match = re.fullmatch(r"(?:>=|<=|=|<|>)\s*(\S+)", term.strip())
                require(match, "Ungültige Versionsregel.")
                version(match[1])
    if current:
        require(data["abhaengigkeiten"] == {} and data["kompatibilitaet"] == REQUIREMENTS,
                "Modulregeln passen nicht zur Vorprüfung.")
    return data


def package():
    meta = manifest(SOURCE, current=True)
    lib = SOURCE / "libexec"
    for helper, suffix in (("fhir-importer", ""), ("kienzlefon-connect", ".connect")):
        expected = {f"{helper}-linux-{arch}" for arch in ("amd64", "arm64")}
        sums = lib / ("SHA256SUMS" + suffix)
        require(regular(sums), "Prüfsummendatei fehlt.")
        for line in sums.read_text().splitlines():
            match = re.fullmatch(r"([a-f0-9]{64})  (\S+)", line)
            require(match and match[2] in expected, "Falsche Prüfsummenliste.")
            name = match[2]
            expected.remove(name)
            require(regular(lib / name) and hashlib.sha256((lib / name).read_bytes()).hexdigest() == match[1],
                    "Prüfsumme der FHIR-Werkzeuge stimmt nicht.")
        require(not expected, "Binärprüfsummen unvollständig.")
    return meta


def config(path):
    require(regular(path), "Middleware-Konfiguration fehlt oder ist keine reguläre Datei.")
    raw = path.read_bytes()
    data = json.loads(raw) if path.suffix == ".json" else tomllib.loads(raw.decode())
    require(isinstance(data, dict) and all(isinstance(data.get(k), dict) for k in ("http", "ami", "gdt")),
            "Middleware-Konfiguration unvollständig.")
    for key in ("app_access", "telephony_control", "call_statistics"):
        section = data.get(key, {})
        require(isinstance(section, dict) and isinstance(section.get("enabled", False), bool),
                "Ungültige Funktionsschalter in der Middleware-Konfiguration.")
    return data


def existing_config():
    path = CONFIG / "config.toml"
    return path if os.path.lexists(path) else CONFIG / "config.json"


def inventory(*, pending=False):
    if not pending:
        require(not os.path.lexists(WORK / "pending.json") and not os.path.lexists(OLD),
                "Unterbrochene Installation. Installer direkt als root zur Wiederherstellung starten.", 6)
    if not any(os.path.lexists(p) for p in (APP, UNIT, existing_config(), STATUS)):
        return EMPTY.copy()
    require(not APP.is_symlink() and not CONFIG.is_symlink() and regular(APP / ".kienzlefon-installed")
            and regular(APP / "bin/server.php") and regular(UNIT),
            "Unvollständige oder nicht verwaltete Installation. Programm, Dienst und Konfiguration prüfen.")
    installed = source_version(APP)
    data = config(existing_config())
    meta = manifest(APP) if os.path.lexists(APP / "modul.json") else {}
    return {"modul": "t2med", "version": installed,
            "funktionen": {"middleware": True, "app_anbindung": data.get("app_access", {}).get("enabled", False)},
            "abhaengigkeiten": meta.get("abhaengigkeiten", {}), "kompatibilitaet": meta.get("kompatibilitaet", {})}


def check_plan(path, action, actual, target, preliminary):
    require(path.is_absolute(), "KIENZLE_PLAN muss einen absoluten Pfad enthalten.")
    plan = metadata(path, 1024 * 1024)
    require(version(plan.get("installer")) >= version("1.13") and plan.get("standort") in (None, "praxis", "internet")
            and isinstance(plan.get("bestand"), dict) and isinstance(plan.get("registriert"), list)
            and isinstance(plan.get("schritte"), list), "Ungültiger Universalinstaller-Plan.")
    before = plan["bestand"]
    require(before.get("t2med") == (actual if actual["version"] else None), "T2med-Bestand hat sich seit der Planung geändert.")
    earlier = {}
    seen = set()
    own = None
    for step in plan["schritte"]:
        require(isinstance(step, dict) and step.get("modul") in ("t2med", FON, PRACTICE, "kienzlefax")
                and step["modul"] not in seen and step.get("aktion") in ("installieren", "konfigurieren", "update"),
                "Ungültiger oder doppelter Planschritt.")
        name = step["modul"]
        seen.add(name)
        version(step.get("version"))
        if name == "t2med":
            own = step
        elif own is None:
            earlier[name] = step
    require(own and own["version"] == target and (preliminary or action == own["aktion"])
            and not set(own).intersection(("rollenplan", "praxis", "zustellung", "t2med", "with-app-telephony")),
            "T2med-Schritt, Aktion oder Version passt nicht zum Plan.")
    components = {}
    for name in REQUIREMENTS:
        state = before.get(name)
        if name in earlier:
            step = earlier[name]
            role = step.get("rollenplan")
            if name == PRACTICE and role:
                require(role in ("app", "app-abholer"), "Eine Praxis-App wird benötigt, kein Abrufkanal.")
            if name == FON and step["aktion"] == "installieren" and own["aktion"] == "installieren":
                require(step.get("t2med") is True, "Fon muss die T2med-Übergabe bereitstellen.")
            if preliminary:
                components[name] = step["version"]
                continue
            state = metadata(REGISTRY / (name + ".json"))
            require(state.get("version") == step["version"], "Vorheriger Planschritt noch nicht abgeschlossen.")
        elif state and name in plan["registriert"]:
            require(metadata(REGISTRY / (name + ".json")) == state, "Abhängigkeit seit der Planung geändert.")
        if state:
            require(isinstance(state, dict) and state.get("modul") == name, "Ungültiger Modulbestand.")
            if own["aktion"] == "installieren":
                feature = "app" if name == PRACTICE else "telefonanlage"
                require(state.get("funktionen", {}).get(feature) is True, "Benötigte App- oder Fon-Rolle fehlt.")
            components[name] = state.get("version")
    if own["aktion"] == "installieren":
        require(PRACTICE in components, "Praxis-App vor T2med einplanen.")
    return own["aktion"], components, set(earlier) if preliminary else set()


def platform_check():
    require(sys.platform == "linux" and os.geteuid() == 0, "Auf dem Linux-Zielserver als root prüfen.")
    os_info = platform.freedesktop_os_release()
    minimum = {"debian": 12, "raspbian": 12, "ubuntu": 24}
    distro = os_info.get("ID")
    require(distro in minimum and (int(os_info.get("VERSION_ID", "0").split(".")[0]) >= minimum[distro]
            or (distro == "raspbian" and os_info.get("VERSION_CODENAME") == "bookworm")),
            "Debian 12+, Raspberry Pi OS Bookworm+ oder Ubuntu 24.04+ erforderlich.")
    require(platform.machine() in ("amd64", "x86_64", "aarch64", "arm64"), "Architektur nicht unterstützt.")
    require(all(shutil.which(x) for x in ("systemctl", "flock", "apt-get", "runuser", "openssl"))
            and Path("/run/systemd/system").is_dir(), "Systemd oder benötigte Systemwerkzeuge fehlen.")
    if Path("/usr/bin/php").exists():
        require(subprocess.run(["/usr/bin/php", "-n", "-r", "exit(PHP_VERSION_ID < 80200 ? 1 : 0);"]).returncode == 0,
                "PHP 8.2 oder neuer erforderlich.")


def idle():
    # A crash can leave the live configuration half-written. Use the validated
    # candidate for occupancy during recovery, before restoring the saved files.
    pending = (WORK / "pending.json").exists()
    path = WORK / "config.toml" if pending else existing_config()
    if path.exists() and config(path).get("telephony_control", {}).get("mode") == "unified":
        # No local Asterisk command, even when both services share one host.
        root = WORK / "app-stage" if pending else APP
        result = subprocess.run(["php", root / "bin/check-connections.php", "--config=" + str(path), "--idle"],
                                capture_output=True, timeout=20)
        require(result.returncode == 0, "Control v2 meldet aktive oder unbekannte Kanäle.", 4)
        return "control"
    # A worker's state says nothing about SIP channels or a fax in progress.
    if not (shutil.which("asterisk") or Path("/etc/asterisk").exists() or FON_PYTHON.exists()):
        return "remote"
    try:
        result = subprocess.run(["asterisk", "-rx", "core show channels count"], capture_output=True,
                                timeout=10, text=True, env=dict(os.environ, LC_ALL="C"))
    except (OSError, subprocess.SubprocessError):
        raise Problem("Asterisk-Kanalstatus derzeit nicht abrufbar.", 4) from None
    counts = re.findall(r"^\s*(\d+) active channels?\s*$", result.stdout, re.M)
    require(result.returncode == 0 and counts == ["0"], "Asterisk belegt oder Kanalstatus unklar. Gespräch oder Fax abwarten.", 4)
    return "local"


def private_key(path):
    return (regular(path) and stat.S_IMODE(path.stat().st_mode) == 0o600 and path.stat().st_size <= 66
            and re.fullmatch(rb"[a-fA-F0-9]{64}(?:\r?\n)?", path.read_bytes()))


def check(action, app, handoff):
    target = package()["version"]
    actual = inventory()
    installed = actual["version"]
    preliminary = action == "pruefen"
    components, future = {}, set()
    if "KIENZLE_PLAN" in os.environ:
        action, components, future = check_plan(Path(os.environ["KIENZLE_PLAN"]), action, actual, target, preliminary)
    if action in ("installieren", "solo"):
        require(not installed, "T2med bereits vorhanden. Update oder Konfiguration wählen.")
        app = action == "installieren"
    if action in ("konfigurieren", "update"):
        require(installed, "T2med ist noch nicht installiert.")
    if installed:
        require(version(installed) <= version(target), "Älteres Paket darf diese Installation nicht ersetzen.")
        if action == "konfigurieren":
            require(installed == target, "Zuerst auf die Paketversion aktualisieren.")
    if "KIENZLE_PLAN" in os.environ:
        require(action in ("installieren", "konfigurieren", "update"), "Unzulässiger Planaufruf.")
    for name, rule in REQUIREMENTS.items():
        path = REGISTRY / (name + ".json")
        if name not in future and os.path.lexists(path):
            state = metadata(path)
            require(state.get("modul") == name, "Falsche Modulkennung im Bestand.")
            if app:
                feature = "app" if name == PRACTICE else "telefonanlage"
                require(state.get("funktionen", {}).get(feature) is True, "Benötigte App- oder Fon-Rolle fehlt.")
            components[name] = state["version"]
        if name in components:
            require(version(components[name]) >= version(rule[2:]), f"{name} {rule} erforderlich.")
    current = config(existing_config()) if installed else {}
    control = current.get("telephony_control", {})
    unified = (control.get("mode") == "unified" or os.getenv("T2MED_UNIFIED") == "1"
               or (not installed and not handoff and (app or (FON in components and version(components[FON]) >= version("3.2")))))
    require(not (unified and handoff), "Control v2 erlaubt keinen AMI-Import.")
    local_fon = FON in components or FON_PYTHON.exists() or HANDOFF.exists() or Path("/etc/kienzlefon/kienzlefon.toml").exists()
    linked = current.get("app_access", {}).get("enabled", False)
    if (app or (linked and PRACTICE in components)) and PRACTICE not in future:
        require(regular(WEB) and regular(WEB.with_name("telepraxis-telephony-schema.json")),
                "Lokale Praxis-App mit Telefonie-Proxy fehlt.")
    if not unified and app and local_fon and FON not in future:
        require(os.access(FON_PYTHON, os.X_OK), "Lokale Fon-Kopplung fehlt. Fon mit T2med-Anbindung einrichten.")
        require(regular(Path(handoff) if handoff else HANDOFF), "Geschützte Fon-Übergabe middleware-connection.toml fehlt.")
        from ami_connection import read_connection, HandoffError
        try:
            read_connection(Path(handoff) if handoff else HANDOFF)
        except HandoffError as error:
            raise Problem(str(error)) from None
        probe = subprocess.run([FON_PYTHON, "-IBm", "kienzlefon.t2med_counters", "describe"],
                               capture_output=True, timeout=20)
        require(probe.returncode == 0, "Lokale Fon-Kopplung, Control-Zugang und Anlagenkennung prüfen.")
        info = json.loads(probe.stdout)
        require(isinstance(info, dict) and info.get("pbx_id"), "Anlagenkennung fehlt in der Fon-Kopplung.")
    if unified:
        # A software-only update keeps the service credentials. Check the proxy
        # capability on initial setup or reconfiguration before enabling phones.
        if (not installed or action == "konfigurieren") and (app or linked) and PRACTICE not in future and regular(WEB):
            proxy = WEB.read_bytes()
            require(b"phone_selection" in proxy
                    and b"call_control_version" in proxy, "Praxis-App mit freier Telefonwahl erforderlich.")
        if not installed and app and FON in components:
            require(version(components[FON]) >= version("3.2"), "Gemeinsame Neueinrichtung der App-Telefonie erfordert Kienzlefon ab 3.2.")
        if PRACTICE in components:
            require(version(components[PRACTICE]) >= version("3.9"), "Gesprächssteuerung v2 erfordert kienzlefon-app ab 3.9.")
    if action in ("update", "pruefen"):
        for section in (control, current.get("app_access", {})):
            if section.get("enabled"):
                require(private_key(Path(section.get("token_file", ""))), "Privater Control- oder App-Schlüssel fehlt.")
        if control.get("routing_token_file"):
            require(private_key(Path(control["routing_token_file"])), "Privater Rufgruppenschlüssel fehlt.")
    platform_check()
    # Binding or pin repair must be possible with the previous endpoint offline.
    # The installer checks occupancy on the verified candidate before activation.
    if FON not in future and (not unified or (control.get("mode") == "unified" and action != "konfigurieren")):
        idle()
    if unified:
        return "control-app" if app else "control"
    return "fon" if app and local_fon else "app" if app else "standard"


def health():
    settings = config(existing_config())["http"]
    addr = urlsplit("http://" + settings["listen"])
    host = {"0.0.0.0": "127.0.0.1", "::": "::1"}.get(addr.hostname, addr.hostname)
    conn = http.client.HTTPConnection(host, addr.port, timeout=5)
    try:
        conn.request("GET", "/healthz", headers={"Host": urlsplit(settings["public_url"]).netloc})
        response = conn.getresponse()
        data = json.loads(response.read(4096))
        require(response.status == 200 and data.get("status") == "ok" and data.get("demo") is False
                and data.get("version") == source_version(SOURCE), "Lokale Laufzeitprüfung fehlgeschlagen.")
    finally:
        conn.close()


def main(args):
    command, *args = args
    if command == "status":
        print(json.dumps(inventory(), separators=(",", ":")))
    elif command == "package":
        package()
    elif command == "check":
        print(check(args[0], args[1] == "yes", args[2]))
    elif command == "idle":
        print(idle())
    elif command == "health":
        health()
    else:
        raise Problem("Unbekannter Modulbefehl.", 1)


if __name__ == "__main__":
    sys.path.insert(0, str(SOURCE / "installer"))
    try:
        main(sys.argv[1:])
    except Problem as error:
        print(error, file=sys.stderr)
        sys.exit(error.code)
    except (OSError, ValueError, TypeError, KeyError, IndexError, AttributeError, RecursionError, subprocess.SubprocessError, http.client.HTTPException):
        print("Modulprüfung fehlgeschlagen. Dateien, Rechte, Plan und Voraussetzungen prüfen.", file=sys.stderr)
        sys.exit(3)
