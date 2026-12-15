"""Run the public Bash entry end to end on a disposable filesystem.

Only allow known file utilities. Stand-ins replace Linux services, root ownership,
Composer download and the interactive questionnaire. The PHP configurator, staging,
key provisioning, inventory, plan validation and durable recovery are real.
"""
import json
import os
from pathlib import Path
import shutil
import subprocess
import socket
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]


class ModuleFlow(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.fs = Path(temp.name).resolve()
        self.tree = self.fs / "source"
        self.tree.mkdir()
        self.bin = self.fs / "tools"
        self.bin.mkdir()
        self.state = self.fs / "var/lib/kienzle"
        self.state.mkdir(parents=True)
        for directory in ("run", "etc/systemd/system", "opt"):
            (self.fs / directory).mkdir(parents=True)
        self.env = dict(os.environ, PATH=str(self.bin), FS=str(self.fs), FIXTURE=str(self.fs / "mock.toml"))
        self.env.pop("KIENZLE_PLAN", None)
        subprocess.run(["bash", "-ec", '. installer/package-files.sh; stage_package_files "$PWD" "$1"', "test", self.tree],
                       cwd=ROOT, check=True)
        for name in ("awk", "bash", "cat", "chmod", "cmp", "cp", "cut", "date", "dirname", "find", "grep", "mkdir", "rm", "rmdir",
                     "mktemp", "openssl", "python3", "sed", "sh", "test", "touch", "tr"):
            (self.bin / name).symlink_to(shutil.which(name))
        self.config = self.fs / "etc/kienzlefon-t2med/config.toml"
        for path in [self.tree / "installer" / n for n in ("module.py", "transaction.py", "install.sh")]:
            text = self.redirect(path.read_text())
            if path.name == "module.py":
                text = text.replace("    platform_check()\n", "    pass\n").replace("        health()\n", "        pass\n")
            if path.name == "install.sh":
                text = text.replace("/usr/bin/php", str(self.bin / "php")).replace('[ -t 0 ]', '[ -r "$FIXTURE" ]')
                text = text.replace('run_configure() { ', 'run_configure() { if [ "$1" = interactive ]; then cp "$FIXTURE" "$2"; return; fi; ')
            path.write_text(text)
        toml = self.redirect((ROOT / "config.example.toml").read_text())
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            toml = toml.replace("0.0.0.0:8766", "127.0.0.1:" + str(sock.getsockname()[1]))
        Path(self.env["FIXTURE"]).write_text(toml.replace('secret = ""', 'secret = "TEST-PRIVATE"'))
        self.tool("composer", f'cp -R "{ROOT}/vendor" ./vendor')
        self.tool("uname", '[ "$1" = -s ] && echo Linux || echo arm64')
        self.tool("id", 'case "$*" in "-u") echo 0;; "-u "*) echo 900;; esac')
        self.tool("getent", 'echo "kienzlefon-t2med:x:900:::/nonexistent:/bin/false"')
        self.tool("mv", f'case "$1" in -T|-fT) shift;; esac; exec {shutil.which("mv")} "$@"')
        self.tool("stat", "echo 0")
        self.tool("install", """
mode=755; directory=no
while [ "$#" -gt 0 ]; do
    case "$1" in -d) directory=yes; shift;; -o|-g) shift 2;; -m) mode=$2; shift 2;; *) break;; esac
done
case "$1" in "$FS"/*) ;; *) exit 20;; esac
if [ "$directory" = yes ]; then mkdir -p "$1"; chmod "$mode" "$1"
else case "$2" in "$FS"/*) ;; *) exit 21;; esac; cp "$1" "$2"; chmod "$mode" "$2"; fi
""")
        self.tool("runuser", 'shift 3; exec "$@"')
        self.tool("php", '''
case "$1" in
    -l|*/check-connections.php|*/check-telephony-control.php|*/check-app-access.php|*/check-app-counters.php) exit 0;;
esac
exec ''' + shutil.which("php") + ' "$@"')
        self.tool("systemctl", '''
echo "$*" >>"$FS/commands"
case "$1" in
  show) echo LoadState=loaded
        if [ -f "$FS/$2.active" ]; then echo ActiveState=active; else echo ActiveState=inactive; fi
        if [ -f "$FS/$2.enabled" ]; then echo UnitFileState=enabled; else echo UnitFileState=disabled; fi;;
  is-active) test -f "$FS/$3.active";;
  restart|start) if [ -e "$FS/fail-once" ]; then mv "$FS/fail-once" "$FS/failed"; exit 1; fi
                 touch "$FS/$2.active";;
  enable) if [ "$2" = --now ]; then touch "$FS/$3.enabled" "$FS/$3.active"; else touch "$FS/$2.enabled"; fi;;
  stop) mv "$FS/$2.active" "$FS/stopped";;
  disable) if [ "$2" = --now ]; then
              [ ! -e "$FS/$3.active" ] || mv "$FS/$3.active" "$FS/helper-stopped"
              [ ! -e "$FS/$3.enabled" ] || mv "$FS/$3.enabled" "$FS/helper-disabled"
           else mv "$FS/$2.enabled" "$FS/disabled"; fi;;
esac
''')
        for tool in ("smbd", "testparm", "flock", "sleep", "chown", "chgrp", "sha256sum", "journalctl"):
            self.tool(tool, "exit 0")

    def redirect(self, text):
        for prefix in ("/var/lib/", "/etc/", "/srv/", "/var/www/", "/run/", "/opt/"):
            text = text.replace(prefix, str(self.fs) + prefix)
        return text

    def tool(self, name, body):
        path = self.bin / name
        path.write_text("#!/bin/sh\nset -e\n" + body + "\n")
        path.chmod(0o700)

    def invoke(self, *args, answer="", code=0):
        result = subprocess.run(["bash", self.tree / "installer/install.sh", *args], cwd=self.fs,
                                text=True, capture_output=True, input=answer, env=self.env, timeout=60)
        self.assertNotIn("TEST-PRIVATE", result.stdout + result.stderr)
        self.assertEqual(result.returncode, code, result.stdout[-550:] + result.stderr[-750:])
        return result.stdout

    def status(self, app):
        actual = json.loads(self.invoke("--status"))
        self.assertEqual(actual["version"], "1.8.3")
        self.assertEqual(actual["funktionen"], {"middleware": True, "app_anbindung": app})
        self.assertEqual(actual, json.loads((self.state / "t2med.json").read_bytes()))
        return actual

    def test_standalone_install_then_failed_update_and_restart(self):
        self.invoke(answer="1\n")
        self.status(False)
        previous = self.config.read_bytes()
        original = self.fs / "opt/kienzlefon-t2med/original"
        original.touch()
        (self.fs / "fail-once").touch()
        self.invoke("--update", code=5)
        self.assertTrue((self.fs / "failed").is_file())
        self.status(False)
        self.assertTrue(original.exists())
        self.assertEqual(self.config.read_bytes(), previous)
        self.invoke("--update")
        self.status(False)
        self.assertFalse(original.exists())
        self.assertEqual(self.config.read_bytes(), previous)
        self.invoke("--konfigurieren", answer="0\n", code=2)
        self.invoke("--installieren", "--with-app-telephony", code=3)

    def test_retire_obsolete_service_only_on_success_and_preserve_credentials(self):
        self.invoke(answer="1\n")
        unit = "kienzlefon-t2med-pairing.service"
        (self.fs/"etc/systemd/system"/unit).touch()
        active, enabled = [self.fs/(unit+suffix) for suffix in (".active",".enabled")]
        active.touch()
        enabled.touch()
        marker = self.config.parent/"pairing.enabled"
        marker.touch()
        token = self.config.parent/"calls.token"
        token.write_text("a"*64)
        token.chmod(0o600)
        import tomllib
        original = self.config.read_text()
        expected = tomllib.loads(original)
        old = original.replace("[app_access]", '[app_access]\nworkplace_mode = "selected"\nallowed_clients = []')
        old = old.replace("[telephony_control]", '[telephony_control]\nrouting_token_file = "/old.token"\nlegacy_routing = true')
        self.config.write_text(old)
        samba = self.fs/"etc/samba/kienzlefon-t2med.conf"
        samba.parent.mkdir(parents=True, exist_ok=True)
        samba.write_text("path = "+expected["gdt"]["root"])
        gdt = self.fs/"srv/kienzlefon-GDT/empfang-1/AUFRUFi.gdt"
        gdt.parent.mkdir(parents=True, exist_ok=True)
        gdt.write_bytes(b"synthetic")
        (self.fs/"fail-once").touch()
        self.invoke("--update", code=5)
        self.assertTrue(active.exists() and enabled.exists())
        self.assertEqual(self.config.read_text(), old)
        self.invoke("--update")
        updated = tomllib.loads(self.config.read_text())
        for table in ("app_access","telephony_control","gdt","clients"):
            self.assertEqual(updated[table], expected[table])
        self.assertEqual(samba.read_text(), "path = "+expected["gdt"]["root"])
        self.assertEqual(gdt.read_bytes(), b"synthetic")
        self.assertFalse(active.exists() or enabled.exists())
        self.assertTrue(marker.exists())
        self.assertEqual(token.read_text(),"a"*64)
        self.assertFalse((self.fs/"opt/kienzlefon-t2med/installer/pairing.py").exists())

    def directory_server(self):
        import http.server
        import threading
        seen = []
        self.config.parent.mkdir(exist_ok=True)
        # Simulate the response to the first enrollment being lost before the config was saved.
        token = self.config.parent / "fon.token"
        token.write_text("c"*64+"\n")
        token.chmod(0o600)
        common = dict(schema_version=2,pbx_id="practice",pbx_epoch="12568498-bfcc-4ab8-bae4-ea21ff18844b",
                      revision="d"*64,available=True)
        installation = "af88ef31-2ed8-44b0-b2f6-09f1814d9d13"
        class Link(http.server.BaseHTTPRequestHandler):
            def log_message(self,*_):
                pass

            def do_POST(self):
                seen.append((self.command,self.path))
                self.send_error(405)

            def do_GET(self):
                seen.append((self.command,self.path))
                responses = {
                    "/control/v2/connection":dict(common,installation_id=installation,clients=[],pending=[],permissions=["directory"]),
                    "/control/v2/directory":dict(common,extensions=[dict(id="300",label="Hausbesuch",state="idle")]),
                    "/control/v2/occupancy":dict(common,active_channels=0,busy=False),
                }
                if self.headers.get("Authorization") != "Bearer "+"c"*64 or self.path not in responses:
                    self.send_error(403)
                    return
                data = json.dumps(responses[self.path]).encode()
                self.send_response(200)
                self.send_header("Content-Type","application/json")
                self.send_header("Content-Length",str(len(data)))
                self.end_headers()
                self.wfile.write(data)
        server = http.server.ThreadingHTTPServer(("127.0.0.1",0),Link)
        threading.Thread(target=server.serve_forever,daemon=True).start()
        self.addCleanup(server.server_close)
        self.addCleanup(server.shutdown)
        return server, token, installation, seen

    def test_control_31_explicit_switch_preserves_existing_service_until_confirmation(self):
        import tomllib
        self.invoke(answer="1\n")
        original = self.config.read_bytes()
        server, token, installation, seen = self.directory_server()
        menu = f"4\n127.0.0.1\nhttp://127.0.0.1:{server.server_port}\n127.0.0.1\n"
        # The PHP prompts and the Python confirmation share a terminal. A pipe
        # can let PHP buffer the line intended for the next process.
        def switch(answer, expected):
            import pty
            master, slave = pty.openpty()
            try:
                os.write(master, (menu+answer+"\n").encode())
                result = subprocess.run(["bash",self.tree/"installer/install.sh","--konfigurieren"],
                                        cwd=self.fs,stdin=slave,capture_output=True,env=self.env,timeout=60)
                self.assertEqual(result.returncode,expected,result.stderr.decode()[-900:])
            finally:
                os.close(master)
                os.close(slave)
        switch("nein",2)
        self.assertEqual(self.config.read_bytes(),original)
        self.assertNotIn(("POST","/control/v2/connection"),seen)
        self.assertTrue((self.fs/"kienzlefon-t2med.service.active").exists())
        switch("ja",0)
        cfg = tomllib.loads(self.config.read_text())
        self.assertEqual(cfg["telephony_control"]["installation_id"],installation)
        self.assertEqual(cfg["ami"]["secret"],"")
        self.assertEqual(token.read_text().strip(),"c"*64)
        self.assertEqual(seen.count(("POST","/control/v2/connection")),0)

    def test_control_32_first_install_and_update_with_only_directory(self):
        import tomllib
        server, token, installation, seen = self.directory_server()
        for name,version,role in (("kienzlefon","3.2","telefonanlage"),("kienzlefon-app","3.9.5","app")):
            (self.state/(name+".json")).write_text(json.dumps(dict(modul=name,version=version,funktionen={role:True,"t2med":True})))
        proxy = self.fs/"var/www/html/telepraxis-telephony.php"
        proxy.parent.mkdir(parents=True)
        proxy.write_text("<?php /* phone_selection call_control_version */ echo '{}';")
        proxy.with_name("telepraxis-telephony-schema.json").write_text("{}")
        self.invoke("--pruefen")
        self.assertFalse(seen)
        self.invoke("--installieren","--with-app-telephony",answer=f"\nhttp://127.0.0.1:{server.server_port}\n127.0.0.1\n")
        before = self.config.read_bytes()
        settings = tomllib.loads(before.decode())
        self.assertEqual(settings["ami"]["secret"],"")
        self.assertEqual(settings["telephony_control"]["installation_id"],installation)
        self.assertEqual(settings["telephony_control"]["mode"],"unified")
        self.assertEqual(settings["telephony_control"]["source_ip"],"127.0.0.1")
        self.assertFalse(settings["call_statistics"]["enabled"])
        self.assertNotIn("c"*64,before.decode())
        self.assertFalse((self.config.parent/"pairing.enabled").exists())
        self.assertFalse((self.config.parent/"calls.token").exists())
        self.assertEqual(seen.count(("POST","/control/v2/connection")),0)
        self.assertNotIn(("POST","/control/v2/pair"),seen)
        self.invoke("--update")
        self.assertEqual(before,self.config.read_bytes())
        self.assertEqual(token.read_text().strip(),"c"*64)
        self.assertEqual(seen.count(("POST","/control/v2/connection")),0)
        self.assertNotIn("kienzlefon-t2med-pairing.service",(self.fs/"commands").read_text())
        self.status(True)

    def test_combined_install_and_paused_update(self):
        proxy = self.fs / "var/www/html/telepraxis-telephony.php"
        proxy.parent.mkdir(parents=True)
        server, token, installation, seen = self.directory_server()
        proxy.write_text("<?php /* phone_selection call_control_version */ echo '{}';")
        proxy.with_name("telepraxis-telephony-schema.json").write_text("{}")
        app = {"modul":"kienzlefon-app","version":"3.9.5","funktionen":{"app":True}}
        (self.state / "kienzlefon-app.json").write_text(json.dumps(app))
        plan = self.fs / "plan.json"
        self.env["KIENZLE_PLAN"] = str(plan)
        data = {"installer":"1.13","standort":"praxis","registriert":["kienzlefon-app"],
                "bestand":{"kienzlefon-app":app},"schritte":[{"modul":"t2med","version":"1.8.3","aktion":"installieren"}]}
        plan.write_text(json.dumps(data))
        self.invoke("--pruefen")
        self.assertFalse(self.config.exists())
        self.invoke("--installieren", "--with-app-telephony",answer=f"\nhttp://127.0.0.1:{server.server_port}\n127.0.0.1\n")
        data["bestand"]["t2med"] = self.status(True)
        data["schritte"][0]["aktion"] = "update"
        plan.write_text(json.dumps(data))
        live = self.fs / "kienzlefon-t2med.service.active"
        live.unlink()
        tracked = [self.config, *self.config.parent.glob("*.token*"), *(self.fs / "etc/kienzlefon-app").iterdir()]
        before = {p: p.read_bytes() for p in tracked}
        self.invoke("--pruefen")
        self.invoke("--update")
        self.status(True)
        self.assertFalse(live.exists())
        self.assertEqual(before, {p: p.read_bytes() for p in tracked})
