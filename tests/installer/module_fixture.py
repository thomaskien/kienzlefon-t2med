"""Private filesystem and systemd stand-in, no installer test path in production."""
from pathlib import Path
import json
import shutil
import sys
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "installer"))
import module as m
import transaction as tx


class ModuleFixture(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name).resolve()
        paths = {name: self.root / str(getattr(m, name)).lstrip("/") for name in
                 ("APP", "CONFIG", "UNIT", "REGISTRY", "STATUS", "WORK", "OLD", "HANDOFF", "FON_PYTHON", "WEB", "PHONE")}
        self.enterContext(patch.multiple(m, **paths))
        m.REGISTRY.parent.mkdir(parents=True)
        self.enterContext(patch.multiple(tx, PENDING=m.WORK / "pending.json", DONE=m.WORK / "committed",
                                        SMB_FILES=[self.root / "smb.conf", self.root / "include.conf"]))
        self.units = {name: dict(active=False, enabled=False) for name in (tx.SERVICE, tx.SMB, tx.ASTERISK_VIEW)}
        self.enterContext(patch.object(tx, "service_state", side_effect=lambda u: dict(self.units[u])))
        self.commands = []
        self.enterContext(patch.object(tx, "ctl", side_effect=self.control))
        self.enterContext(patch.dict("os.environ", {}))
        m.os.environ.pop("KIENZLE_PLAN", None)

    def control(self, cmd, unit=None):
        self.commands.append((cmd, unit))
        if cmd in ("enable", "disable"):
            self.units[unit]["enabled"] = cmd == "enable"
        if cmd in ("stop", "start"):
            self.units[unit]["active"] = cmd == "start"

    @staticmethod
    def write(path, data):
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(data)

    def binary(self, legacy=False):
        self.write(m.APP / ".kienzlefon-installed", "")
        self.write(m.APP / "bin/server.php", "previous" if legacy else "current")
        self.write(m.APP / "src/Version.php", (ROOT / "src/Version.php").read_text().replace("1.8.1", "1.5.8" if legacy else "1.8.1"))
        if not legacy:
            shutil.copyfile(ROOT / "modul.json", m.APP / "modul.json")

    def install(self, legacy=True, linked=False, paused=False):
        self.binary(legacy)
        self.write(m.UNIT, "managed unit")
        self.units[tx.SERVICE].update(active=not paused, enabled=True)
        config = (ROOT / "config.example.toml").read_text().replace('secret = ""', 'secret = "TEST-NEVER-LOG"')
        if linked:
            config = config.replace("[app_access]\nenabled = false", "[app_access]\nenabled = true")
        self.write(m.CONFIG / "config.toml", config)
        if not legacy:
            m.REGISTRY.mkdir(exist_ok=True, parents=True)
            tx.atomic(m.STATUS, m.inventory())

    def stage(self):
        tx.prepare()
        shutil.copyfile(m.existing_config(), m.WORK / "config.toml")

    def update(self):
        self.stage()
        tx.arm("update", False, False, "", False, False)
        m.APP.rename(m.OLD)
        self.binary()
