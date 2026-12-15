"""Contract checks without creating a distribution archive or changing host files."""
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import unittest
from unittest.mock import patch

from module_fixture import ModuleFixture, ROOT, m, tx

UNIVERSAL = ROOT.parent / "kombi-installer-fon-fax/kienzlefon-installieren.sh"


class ModuleTests(ModuleFixture):
    def setUp(self):
        super().setUp()
        self.enterContext(patch.object(m, "platform_check"))
        self.enterContext(patch.object(m, "idle"))
        self.plan = self.root / "plan.json"

    def setplan(self, steps, initial=None):
        data = {"installer": "1.13", "standort": "praxis", "bestand": initial or {},
                "registriert": [], "schritte": steps}
        self.write(self.plan, json.dumps(data))
        os.environ["KIENZLE_PLAN"] = str(self.plan)

    def test_inventory_without_status_and_unknown_or_stale_version(self):
        self.assertEqual(m.inventory(), m.EMPTY)
        self.install(linked=True)
        self.assertFalse(m.STATUS.exists())
        self.write(m.STATUS, '{"modul":"t2med","version":"9.9","secret":"WRONG"}')
        view = m.inventory()
        self.assertEqual(view["version"], "1.5.8")
        self.assertTrue(view["funktionen"]["app_anbindung"])
        self.assertEqual(view["kompatibilitaet"], {})
        self.assertNotIn("WRONG", json.dumps(view))
        self.write(m.APP / "src/Version.php", "unknown")
        with self.assertRaises(m.Problem) as e:
            m.inventory()
        self.assertEqual(e.exception.code, 3)

    def test_install_update_and_configuration_guards(self):
        self.assertEqual(m.check("solo", False, ""), "standard")
        with self.assertRaises(m.Problem):
            m.check("update", False, "")
        self.install()
        for action in ("installieren", "solo", "konfigurieren"):
            with self.assertRaises(m.Problem):
                m.check(action, False, "")
        self.assertEqual(m.check("update", False, ""), "standard")
        self.binary()
        self.assertEqual(m.check("konfigurieren", False, ""), "standard")
        self.assertFalse(m.STATUS.exists())

    def test_readonly_planned_dependencies_and_immediate_recheck(self):
        steps = [dict(modul=m.PRACTICE, version="3.9.5", aktion="installieren", rollenplan="app"),
                 dict(modul=m.FON, version="3.1", aktion="installieren", t2med=True),
                 dict(modul="t2med", version="1.8.1", aktion="installieren")]
        self.setplan(steps)
        with self.assertRaisesRegex(m.Problem, "3.2"):
            m.check("pruefen", False, "")
        steps[1]["version"] = "3.2"
        self.setplan(steps)
        original = self.plan.read_bytes()
        self.assertEqual(m.check("pruefen", False, ""), "control-app")
        self.assertFalse(m.REGISTRY.exists())
        with self.assertRaises(m.Problem):
            m.check("installieren", True, "")
        for name, ver, role in [(m.FON, "3.2", "telefonanlage"), (m.PRACTICE, "3.9.5", "app")]:
            self.write(m.REGISTRY / (name + ".json"), json.dumps(dict(modul=name, version=ver, funktionen={role: True})))
        self.write(m.WEB, "call_control_version")
        self.write(m.WEB.with_name("telepraxis-telephony-schema.json"), "{}")
        with self.assertRaisesRegex(m.Problem, "Telefonwahl"):
            m.check("installieren", True, "")
        self.write(m.WEB, "phone_selection call_control_version")
        self.assertEqual(m.check("installieren", True, ""), "control-app")
        self.assertEqual(self.plan.read_bytes(), original)
        self.assertFalse(m.STATUS.exists())
        self.assertFalse(m.WORK.exists())

    def test_app_only_combination_and_bad_plans(self):
        app = dict(modul=m.PRACTICE, version="3.9.1", aktion="installieren", rollenplan="app-abholer")
        own = dict(modul="t2med", version="1.8.1", aktion="installieren")
        self.setplan([app, own])
        self.assertEqual(m.check("pruefen", False, ""), "control-app")
        for steps in ([own, app], [own], [app, own, own], [app, own | dict(version="1.6.0")],
                      [app | dict(rollenplan="kanal"), own], [app | dict(version="3.8.1"), own],
                      [app, own | dict(rollenplan="app")]):
            self.setplan(steps)
            with self.assertRaises(m.Problem):
                m.check("pruefen", False, "")
        os.environ["KIENZLE_PLAN"] = "relative"
        with self.assertRaises(m.Problem):
            m.check("pruefen", False, "")

    def test_existing_link_and_old_proxy_can_be_checked_and_updated_without_repair(self):
        self.install(legacy=False, linked=True)
        for name, ver, role in [(m.FON, "3.1", "telefonanlage"), (m.PRACTICE, "3.9.4", "app")]:
            self.write(m.REGISTRY / (name + ".json"), json.dumps(dict(modul=name, version=ver, funktionen={role: True})))
        self.write(m.WEB, "call_control_version")
        self.write(m.WEB.with_name("telepraxis-telephony-schema.json"), "{}")
        path = m.existing_config()
        previous = path.read_text().replace('mode = "legacy"', 'mode = "unified"')
        previous = previous.replace("[telephony_control]\nenabled = false", "[telephony_control]\nenabled = true")
        previous = previous.replace('/etc/kienzlefon-t2med/', str(m.CONFIG)+'/')
        for name in ("app.token","control.token"):
            key = m.CONFIG/name
            self.write(key, name[0]*64)
            key.chmod(0o600)
        self.write(path,previous)
        for action in ("pruefen","update"):
            self.assertEqual(m.check(action,False,""),"control")
            self.assertEqual(path.read_text(),previous)

    def test_update_plan_matches_installed_state_without_roles(self):
        self.install()
        step = dict(modul="t2med", version="1.8.1", aktion="update")
        self.setplan([step], {"t2med": m.inventory()})
        self.assertEqual(m.check("pruefen", False, ""), "standard")
        self.assertEqual(m.check("update", False, ""), "standard")
        with self.assertRaises(m.Problem):
            m.check("konfigurieren", False, "")
        self.binary()
        with self.assertRaises(m.Problem):
            m.check("update", False, "")

    def test_staged_entry_and_package_verification_from_foreign_directory(self):
        tree = self.root / "t2med"
        tree.mkdir()
        subprocess.run(["bash", "-ec", '. installer/package-files.sh; stage_package_files "$PWD" "$1"', "test", tree],
                       cwd=ROOT, check=True)
        script = tree / "installer/install.sh"
        def run(*args, answer=""):
            return subprocess.run(["bash", script, *args], input=answer, cwd=self.root, capture_output=True, text=True)
        self.assertEqual(run("--dry-run").returncode, 0)
        self.assertEqual(run(answer="0\n").returncode, 2)
        self.assertNotEqual(run("--update", "--with-app-telephony").returncode, 0)
        self.assertEqual(run("--installieren").returncode, 3)
        self.assertNotEqual(run("--status", "--update").returncode, 0)
        # Redirect only the inventory paths in the disposable test copy.
        module = tree / "installer/module.py"
        self.write(module, module.read_text().replace('Path("/', 'Path("' + str(self.root) + '/'))
        os.environ["KIENZLE_PLAN"] = "ignored-by-status"
        self.assertEqual(json.loads(run("--status").stdout), m.EMPTY)
        self.install()
        before = m.existing_config().read_bytes()
        reply = run("--status")
        self.assertEqual(reply.returncode, 0, reply.stderr)
        self.assertEqual(json.loads(reply.stdout), m.inventory())
        self.assertNotIn("TEST-NEVER-LOG", reply.stdout + reply.stderr)
        self.assertEqual(m.existing_config().read_bytes(), before)
        self.assertFalse(m.STATUS.exists())
        self.write(m.APP / "src/Version.php", "bad")
        reply = run("--status")
        self.assertEqual((reply.returncode, reply.stdout), (3, ""))
        self.write(tree / "libexec/kienzlefon-connect-linux-arm64", "bad")
        reply = run("--pruefen")
        self.assertEqual(reply.returncode, 3)
        self.assertIn("Prüfsumme", reply.stderr)
        (tree / "composer.lock").unlink()
        self.assertIn("composer.lock", run("--pruefen").stderr)
        self.assertFalse((tree / "installer/__pycache__").exists())

    @unittest.skipUnless(UNIVERSAL.exists(), "Universalinstaller als Nachbarprojekt erforderlich")
    def test_real_universalinstaller_manifest_status_arguments_and_verification(self):
        # Use the actual parser and verifier, without invoking setup, network or package creation.
        code = UNIVERSAL.read_text().split("<<'PYTHON_TOOL'\n", 1)[1].rsplit("\nPYTHON_TOOL", 1)[0]
        self.install(legacy=False, linked=True)
        calls = """
REGISTRY = Path(sys.argv[4])
meta = manifest_data(T2, Path(sys.argv[5]).read_bytes())
assert arguments(T2, {'aktion':'installieren'}) == ['--installieren','--with-app-telephony']
assert arguments(T2, {'aktion':'update'}) == ['--update']
actual = status_data(T2, sys.stdin.buffer.read())
verify_result({'modul':T2, 'aktion':'installieren', 'version':meta['version']}, None, actual)
verify_result({'modul':T2, 'aktion':'update', 'version':meta['version']}, actual, actual)
"""
        result = subprocess.run([sys.executable, "-IB", "-c", "__name__='reference'\n" + code + calls,
                                 UNIVERSAL, "1.13", "--status", m.REGISTRY, ROOT / "modul.json"],
                                input=json.dumps(m.inventory()), text=True, capture_output=True)
        self.assertEqual(result.returncode, 0, result.stderr)


class ChannelTests(unittest.TestCase):
    def test_no_dependency_on_worker_activity(self):
        for text, expected in (("0 active channels\n0 active calls", 0), ("1 active channel", 4),
                               ("2 active channels", 4), ("0 active calls", 4), ("", 4)):
            with patch.object(shutil, "which", return_value="/usr/sbin/asterisk"), patch.object(
                    subprocess, "run", return_value=subprocess.CompletedProcess([], 0, stdout=text)) as cmd:
                if expected:
                    with self.assertRaises(m.Problem) as e:
                        m.idle()
                    self.assertEqual(e.exception.code, expected)
                else:
                    m.idle()
                self.assertEqual(cmd.call_args.args[0], ["asterisk", "-rx", "core show channels count"])
