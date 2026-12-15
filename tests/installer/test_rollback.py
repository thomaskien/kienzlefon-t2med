"""Exercise the actual durable transaction and repeated recovery on isolated files."""
import contextlib
import io
import json
from unittest.mock import patch
from module_fixture import ModuleFixture, ROOT, m, tx


class RollbackTests(ModuleFixture):
    def test_before_program_replace_and_stop(self):
        self.install()
        self.stage()
        tx.arm("update", False, False, "", False, False)
        self.control("stop", tx.SERVICE)
        tx.restore()
        self.assertTrue(self.units[tx.SERVICE]["active"])
        self.assertEqual(m.inventory()["version"], "1.5.8")
        self.assertFalse(m.STATUS.exists())

    def test_crash_and_next_start_restore_old_files_and_active_disabled_service(self):
        self.install(linked=True)
        self.units[tx.SERVICE]["enabled"] = False
        previous = m.inventory()
        self.assertTrue(previous["funktionen"]["app_anbindung"])
        m.REGISTRY.mkdir(parents=True)
        tx.atomic(m.STATUS, previous)
        old = m.existing_config().read_bytes()
        self.update()
        self.write(m.UNIT, "new")
        self.write(m.existing_config(), "broken")
        self.write(m.STATUS, "broken")
        self.control("enable", tx.SERVICE)
        for unused in range(2):
            with self.assertRaises(m.Problem) as e:
                m.inventory()
            self.assertEqual(e.exception.code, 6)
            self.assertEqual(m.STATUS.read_text(), "broken")
        with self.assertRaises(m.Problem) as e:
            tx.prepare()
        self.assertEqual(e.exception.code, 5)
        self.assertEqual(m.inventory(), previous)
        self.assertEqual(json.loads(m.STATUS.read_text()), previous)
        self.assertEqual(m.existing_config().read_bytes(), old)
        self.assertEqual(m.UNIT.read_text(), "managed unit")
        self.assertEqual(self.units[tx.SERVICE], dict(active=True, enabled=False))
        self.assertFalse(m.WORK.exists())
        self.assertFalse(m.OLD.exists())

    def test_failed_first_json_migration_preserves_legacy_and_pause(self):
        self.install(paused=True)
        m.existing_config().unlink()
        old = (ROOT / "config.example.json").read_bytes()
        m.existing_config().write_bytes(old)
        tx.prepare()
        self.write(m.WORK / "config.toml", (ROOT / "config.example.toml").read_text())
        tx.arm("update", False, False, "", False, False)
        m.APP.rename(m.OLD)
        self.binary()
        self.write(m.CONFIG / "config.toml", "new")
        self.control("start", tx.SERVICE)
        tx.restore()
        self.assertFalse((m.CONFIG / "config.toml").exists())
        self.assertEqual(m.existing_config().read_bytes(), old)
        self.assertFalse(self.units[tx.SERVICE]["active"])

    def test_rollback_failure_retains_evidence_and_can_be_repeated(self):
        self.install()
        self.update()
        self.control("stop", tx.SERVICE)
        with patch.object(tx, "ctl", side_effect=OSError):
            with self.assertRaises(OSError):
                tx.restore()
        self.assertTrue(tx.PENDING.is_file())
        tx.restore()
        self.assertTrue(self.units[tx.SERVICE]["active"])
        self.assertEqual(m.inventory()["version"], "1.5.8")

    def test_new_install_fails_restores_asterisk_source_and_samba(self):
        self.write(m.PHONE, "old source")
        self.write(tx.SMB_FILES[0], "old samba")
        self.units[tx.ASTERISK_VIEW].update(active=True, enabled=True)
        tx.prepare()
        token = m.CONFIG / "app.token"
        tx.arm("installieren", True, True, str(token), True, False)
        self.install()
        self.control("stop", tx.ASTERISK_VIEW)
        self.control("disable", tx.ASTERISK_VIEW)
        self.control("start", tx.SMB)
        self.write(token, "new")
        self.write(m.PHONE, "new")
        self.write(tx.SMB_FILES[0], "new")
        with self.assertRaises(m.Problem) as e:
            tx.main(["recover"])
        self.assertEqual(e.exception.code, 5)
        self.assertEqual(m.inventory(), m.EMPTY)
        self.assertFalse(token.exists())
        self.assertEqual(m.PHONE.read_text(), "old source")
        self.assertEqual(tx.SMB_FILES[0].read_text(), "old samba")
        self.assertTrue(self.units[tx.ASTERISK_VIEW]["active"])
        self.assertFalse(self.units[tx.SMB]["active"])
        self.assertFalse(self.units[tx.SERVICE]["enabled"])

    def test_successful_update_keeps_paused_service_and_all_metadata(self):
        self.install(linked=True, paused=True)
        before = m.existing_config().read_bytes()
        self.update()
        tx.commit(False)
        self.assertEqual(m.existing_config().read_bytes(), before)
        self.assertFalse(self.units[tx.SERVICE]["active"])
        self.assertTrue(self.units[tx.SERVICE]["enabled"])
        self.assertFalse(self.commands)
        self.assertEqual(json.loads(m.STATUS.read_text()), m.inventory())
        self.assertEqual(m.STATUS.stat().st_mode & 0o777, 0o600)
        self.assertNotIn("TEST-NEVER-LOG", m.STATUS.read_text())
        self.assertTrue(m.inventory()["funktionen"]["app_anbindung"])
        self.assertFalse(m.OLD.exists())

    def test_refuse_new_functions_during_update(self):
        self.install()
        self.update()
        path = m.existing_config()
        self.write(path, path.read_text().replace("[app_access]\nenabled = false", "[app_access]\nenabled = true"))
        with self.assertRaises(m.Problem):
            tx.commit(False)
        tx.restore()
        self.assertFalse(m.inventory()["funktionen"]["app_anbindung"])

    def test_disable_must_be_confirmed_again_after_abort(self):
        self.install(linked=True)
        self.stage()
        self.write(m.PHONE, "// Kienzlefon Installer: asterisk")
        path = m.WORK / "config.toml"
        path.write_text(path.read_text().replace("[app_access]\nenabled = true", "[app_access]\nenabled = false"))
        for answer in ("\n", "nein\n", ""):
            with patch("sys.stdin", io.StringIO(answer)), contextlib.redirect_stderr(io.StringIO()) as err:
                with self.assertRaises(m.Problem) as e:
                    tx.confirm_changes(True)
                self.assertEqual(e.exception.code, 2)
                self.assertIn("Asterisk-Anzeigedienst", err.getvalue())
                self.assertIn("App-Zugriff", err.getvalue())
                self.assertTrue(m.inventory()["funktionen"]["app_anbindung"])
                self.assertFalse(tx.PENDING.exists())
