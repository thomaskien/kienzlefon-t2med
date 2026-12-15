"""Private, restartable installer transaction. The shell holds the telephony lock."""
import json
import os
import shutil
import stat
import subprocess
import sys
import tempfile
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import module as m

PENDING = m.WORK / "pending.json"
DONE = m.WORK / "committed"
SERVICE = "kienzlefon-t2med.service"
ASTERISK_VIEW = "kienzlefon-app-asterisk.service"
SMB = "smbd.service"
SMB_FILES = [Path("/etc/samba/smb.conf"), Path("/etc/samba/kienzlefon-t2med.conf")]


def atomic(path, value):
    fd, tmp = tempfile.mkstemp(dir=path.parent, prefix=".t2med-")
    try:
        with os.fdopen(fd, "w") as out:
            json.dump(value, out, sort_keys=True, separators=(",", ":"))
            out.write("\n")
            out.flush()
            os.fsync(out.fileno())
        os.replace(tmp, path)
        sync_dir(path.parent)
    finally:
        Path(tmp).unlink(missing_ok=True)


def sync_dir(path):
    fd = os.open(path, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def safe_dir(path, private=False):
    mode = path.lstat()
    m.require(stat.S_ISDIR(mode.st_mode) and mode.st_uid == os.geteuid()
              and not mode.st_mode & (0o077 if private else 0o022), "Unsicheres Installer-Verzeichnis.", 6)


def service_state(unit):
    result = subprocess.run(["systemctl", "show", unit, "-p", "ActiveState", "-p", "UnitFileState", "-p", "LoadState"],
                            capture_output=True, text=True, timeout=20)
    values = dict(line.split("=", 1) for line in result.stdout.splitlines() if "=" in line)
    if values.get("LoadState") == "not-found":
        return {"active": False, "enabled": False}
    m.require(result.returncode == 0 and values.get("ActiveState") in ("active", "inactive", "failed")
              and values.get("UnitFileState") in ("enabled", "disabled", "static", "masked", "enabled-runtime", "indirect"),
              "Dienstzustand unklar. Später erneut versuchen.", 4)
    return {"active": values["ActiveState"] == "active", "enabled": values["UnitFileState"] == "enabled"}


def cleanup():
    if DONE.exists() and m.OLD.exists():
        m.require(m.regular(m.OLD / ".kienzlefon-installed"), "Sicherung manuell prüfen.", 6)
        shutil.rmtree(m.OLD)
    m.require(not os.path.lexists(m.OLD), "Verwaiste Sicherung unter /opt. Manuell prüfen.", 6)
    if m.WORK.exists():
        shutil.rmtree(m.WORK)


def prepare():
    m.REGISTRY.mkdir(mode=0o755, exist_ok=True)
    safe_dir(m.REGISTRY)
    if os.path.lexists(m.WORK):
        safe_dir(m.WORK, private=True)
        if os.path.lexists(PENDING):
            m.idle()
            restore()
            raise m.Problem("Unterbrechung erkannt. Vorherigen Stand wiederhergestellt. Bitte Vorgang erneut starten.", 5)
    cleanup()
    m.WORK.mkdir(mode=0o700)


def arm(action, samba, local, service_token, switch, legacy_fon):
    # All backups precede the first managed write. The program itself is
    # renamed on the same filesystem only after the service has stopped.
    before = m.inventory()
    targets = [m.STATUS, m.CONFIG / "config.toml", m.UNIT]
    units = [SERVICE]
    if (m.WORK / "retire-helper").exists():
        units.append("kienzlefon-t2med-pairing.service")
    if samba:
        targets += SMB_FILES
        units.append(SMB)
    if local:
        targets += [m.PHONE] + [m.PHONE.parent / ("t2med-token" + s) for s in ("", ".lookup", ".workplace")]
    if switch:
        units.append(ASTERISK_VIEW)
    if service_token:
        targets += [Path(service_token + s) for s in ("", ".lookup", ".workplace")]
    for name in ("control", "routing", "counters"):
        if (m.WORK / (name + ".token")).exists() or (name == "counters" and legacy_fon):
            targets.append(m.CONFIG / (name + ".token"))
    services = {unit: service_state(unit) for unit in units}
    m.require(before["version"] or not services[SERVICE]["active"], "Nicht verwalteter Dienst läuft bereits.")
    files = []
    for index, path in enumerate(targets):
        m.require(path.is_absolute() and not path.is_symlink(), "Unsicheres Installationsziel.")
        exists = os.path.lexists(path)
        if exists:
            m.require(m.regular(path), "Installationsziel ist keine reguläre Datei.")
            subprocess.run(["cp", "-p", "--", path, m.WORK / f"save-{index}"], check=True)
        files.append([str(path), exists])
    if before["version"] and action == "update":
        m.require(m.config(m.WORK / "config.toml").get("app_access", {}).get("enabled", False)
                  == before["funktionen"]["app_anbindung"], "Update würde die App-Anbindung ändern.")
    atomic(PENDING, {"before": before, "action": action, "files": files, "services": services, "legacy_fon": legacy_fon})
    return services[SERVICE]["active"]


def confirm_changes(local):
    existing = m.config(m.existing_config()) if m.existing_config().exists() else {}
    new = m.config(m.WORK / "config.toml")
    consequences = []
    previous = existing.get("clients") or {}
    clients = new.get("clients") or {}
    for key, old in previous.items():
        if old.get("extension") != clients.get(key, {}).get("extension"):
            consequences.append(f"GDT-Ziel {key} verliert die Zuordnung für Nebenstelle {old['extension']}.")
    for section, name in (("app_access", "App-Zugriff"), ("call_statistics", "Anrufstatistik"),
                          ("telephony_control", "Anlagensteuerung")):
        if existing.get(section, {}).get("enabled") and not new.get(section, {}).get("enabled"):
            consequences.append(name + " wird deaktiviert.")
    if new.get("telephony_control", {}).get("mode") == "unified":
        if existing and existing.get("telephony_control", {}).get("mode") != "unified":
            consequences.append("Control v2 übernimmt die Telefonie. AMI und die bisherige Kopplung der Middleware werden beendet.")
    provider = existing.get("patients", {}).get("provider")
    if provider and provider != new.get("patients", {}).get("provider"):
        consequences.append(f"Die App verwendet für die Patientensuche nicht mehr {provider.upper()}.")
    if existing and existing["gdt"].get("root") != new["gdt"].get("root"):
        consequences.append("Die bisherigen Arbeitsplatzpfade erhalten keine neuen GDT-Aufrufe.")
    switch = False
    if local and m.PHONE.exists():
        m.require(m.regular(m.PHONE), "Ungültige App-Konfiguration.")
        lines = m.PHONE.read_text().splitlines()
        switch = "// Kienzlefon Installer: asterisk" in lines
        if switch:
            consequences.append("Die App wechselt zu T2med. Der bisherige lokale Asterisk-Anzeigedienst wird gestoppt und deaktiviert.")
        elif "// Kienzlefon Installer: t2med" not in lines:
            consequences.append("Die vorhandene Telefoniequelle der App wird durch die lokale T2med-Verbindung ersetzt.")
    if consequences:
        print("\n".join(consequences), file=sys.stderr)
        print("Diese Änderungen ausdrücklich durchführen? [ja/Nein] ", file=sys.stderr, end="", flush=True)
        m.require(sys.stdin.readline().strip().lower() in ("ja", "j"), "Umstellung abgebrochen.", 2)
    print("1" if switch else "0")


def restore_file(path, existed, index):
    m.require(not path.is_symlink(), "Wiederherstellungsziel wurde verändert.", 6)
    if not existed:
        path.unlink(missing_ok=True)
        return
    source = m.WORK / f"save-{index}"
    m.require(m.regular(source), "Sicherung fehlt.", 6)
    if m.regular(path) and os.path.samefile(source, path):
        return
    fd, temp = tempfile.mkstemp(dir=path.parent, prefix=".t2med-restore-")
    os.close(fd)
    try:
        subprocess.run(["cp", "-p", "--", source, temp], check=True)
        os.replace(temp, path)
    finally:
        Path(temp).unlink(missing_ok=True)


def ctl(*args):
    subprocess.run(["systemctl", *args], check=True, timeout=90)


def restore():
    state = m.metadata(PENDING)
    previous = state["before"]
    # Repeating this routine is safe even if a previous restore was interrupted.
    replaced = m.OLD.exists() or (not previous["version"] and m.APP.exists())
    helper = "kienzlefon-t2med-pairing.service"
    if replaced and helper in state["services"]:
        actual = service_state(helper)
        if actual["active"]:
            ctl("stop", helper)
        if actual["enabled"] and not state["services"][helper]["enabled"]:
            ctl("disable", helper)
    if replaced and service_state(SERVICE)["active"]:
        ctl("stop", SERVICE)
    if not previous["version"] and service_state(SERVICE)["enabled"]:
        ctl("disable", SERVICE)
    if (m.WORK / "fon-applying").exists():
        work = m.WORK / "legacy-plan" if state["legacy_fon"] else m.WORK
        subprocess.run([m.FON_PYTHON, "-Im", "kienzlefon.t2med_counters", "rollback", "--work", work], check=True)
    if replaced:
        if previous["version"]:
            m.require(m.regular(m.OLD / ".kienzlefon-installed")
                      and m.source_version(m.OLD) == previous["version"], "Alte Programmversion fehlt.", 6)
        if m.APP.exists():
            shutil.rmtree(m.APP)
        if previous["version"]:
            m.OLD.rename(m.APP)
    for i, (path, existed) in enumerate(state["files"]):
        restore_file(Path(path), existed, i)
    ctl("daemon-reload")
    for unit, was in state["services"].items():
        now = service_state(unit)
        if now["enabled"] != was["enabled"]:
            ctl("enable" if was["enabled"] else "disable", unit)
        if was["active"] != now["active"]:
            ctl("start" if was["active"] else "stop", unit)
        elif unit == SMB and was["active"]:
            ctl("reload", unit)
        m.require(service_state(unit) == was, "Dienstzustand konnte nicht wiederhergestellt werden.", 6)
    m.require(m.inventory(pending=True) == previous, "Bestand nach Rücknahme unklar.", 6)
    PENDING.unlink()
    cleanup()


def commit(expect_app):
    state = m.metadata(PENDING)
    after = m.inventory(pending=True)
    m.require(after["version"] == m.source_version(m.SOURCE), "Falsche Version nach Installation.")
    if expect_app:
        m.require(after["funktionen"]["app_anbindung"], "App-Anbindung fehlt.")
    if state["action"] == "update":
        m.require(state["before"]["funktionen"] == after["funktionen"], "Funktionsverlust beim Update.")
    expected = state["services"][SERVICE] if state["before"]["version"] else {"enabled": True, "active": True}
    m.require(service_state(SERVICE) == expected, "Dienstzustand nach Aktivierung unerwartet.")
    atomic(m.STATUS, after)
    m.require(m.metadata(m.STATUS) == after, "Status konnte nicht bestätigt werden.")
    PENDING.rename(DONE)
    sync_dir(m.WORK)
    cleanup()


def main(args):
    command, *args = args
    if command == "check-control-directory":
        safe_dir(m.CONFIG)
        return
    if command == "prepare":
        prepare()
        return
    safe_dir(m.REGISTRY)
    safe_dir(m.WORK, private=True)
    if command == "confirm":
        confirm_changes(args[0] == "yes")
    elif command == "arm":
        active = arm(args[0], args[1] == "0", args[2] == "yes", args[3], args[4] == "1", args[5] == "1")
        print(int(active))
    elif command == "commit":
        commit(args[0] == "yes")
    elif command == "recover":
        if PENDING.exists():
            restore()
            raise m.Problem("Vorheriger Stand wiederhergestellt.", 5)
        cleanup()
    else:
        raise m.Problem("Ungültiger Transaktionsaufruf.", 1)


if __name__ == "__main__":
    try:
        main(sys.argv[1:])
    except m.Problem as error:
        print(error, file=sys.stderr)
        sys.exit(6 if sys.argv[1] in ("prepare", "recover") and error.code not in (4, 5) else error.code)
    except (OSError, ValueError, TypeError, KeyError, AttributeError, IndexError, subprocess.SubprocessError):
        print("Installation oder Wiederherstellung fehlgeschlagen. Geschützte Sicherung prüfen.", file=sys.stderr)
        sys.exit(6 if sys.argv[1] in ("prepare", "recover") else 1)
