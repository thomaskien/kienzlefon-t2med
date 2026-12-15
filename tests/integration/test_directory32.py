"""PHP App proxy boundary and real Fon 3.2 HTTP handlers. All call legs are synthetic."""
from dataclasses import replace
import hashlib
import json
import os
import pty
import secrets
import subprocess
import time
import unittest

import test_calls_v2 as base
from test_calls_v2 import new_id, wait_for, ROOT, FON


@unittest.skipUnless((FON/"docs/CONTROL-V2-3.2.md").exists(), "Fon 3.2 erforderlich")
class DirectoryMode(base.CallsV2, unittest.TestCase):
    def setUp(self):
        self.choices = {}
        base.CallsV2.setUp(self)
        self.fon.shared_link = {"source":"127.0.0.1"}
        self.plant.channels = lambda: {}
        self.fon.statistics.capture([], 1)
        self.scopes = ["directory", "read", "dial", "transfer", "routing"]
        self.config["app_access"].update(workplace_mode="selected",allowed_clients=["laptop"])
        self.fon.config = replace(self.fon.config,routing_policy=replace(self.fon.config.routing_policy,remote_enabled=True))
        if self._testMethodName.startswith("test_install"):
            return
        self.setup_link()
        self.choose("desk","201")
        self.choose("laptop","300")
        self.choose("second","300")

    def setup_link(self, legacy=False):
        from kienzlefon.control_link import sha
        cfg = self.fon.config
        token = self.root/"fon.token"
        key = self.tokens["link"] = secrets.token_hex(32)
        token.write_text(key)
        token.chmod(0o600)
        if legacy:
            # Import an existing record, never submit phone grants via the wire.
            self.installation = new_id()
            with self.fon.links.transaction(cfg) as data:
                legacy_rows = {"laptop":dict(extension="300",permissions=self.scopes[1:])}
                data["entries"][self.installation] = dict(enabled=True, directory_allowed=True, directory_mode=False,hash=sha(key),
                    permissions=self.scopes,approved=legacy_rows,requested=legacy_rows)
        else:
            body = dict(code=self.fon.links.issue(cfg,self.scopes,directory_allowed=True),token_sha256=sha(key),
                        phone_access=dict(mode="directory"))
            self.installation, _ = self.fon.links.pair(cfg,body)
        self.config["telephony_control"].update(mode="unified",installation_id=self.installation,
            token_file=str(token),routing_token_file="",legacy_routing=False)
        self.start()

    def start(self):
        base.CallsV2.start(self)
        wait_for(lambda: self.raw("capabilities",dict(abfrage="telefonie"))[1].get("directory_available"))

    def raw(self, action, body, who="laptop", selection="", **extra):
        self.calls.synced = time.monotonic()
        headers = {"X-Kienzlefon-Pbx-Id":"praxis","X-Kienzlefon-User":hashlib.sha256(who.encode()).hexdigest()}
        if selection:
            headers["X-Kienzlefon-Selection"] = selection
        status,result = base.CallsV2.api(self,action,body,extra={**headers,**extra})
        for forbidden in ('"client_id"', '"source_extension"', '"instance_id"', '"session"', '"_owner"'):
            self.assertNotIn(forbidden,json.dumps(result))
        return status,result

    def choose(self, who, extension):
        status,answer = self.raw("select-phone",dict(extension=extension),who)
        self.assertEqual(status,200,answer)
        self.assertTrue(answer["desk_available"])
        self.assertEqual(answer["extension"],extension)
        self.choices[who] = (extension,answer["selection"])
        return answer

    def api(self, action, body=None, seat="laptop", auth="app.workplace", **kwargs):
        if not auth:
            return base.CallsV2.api(self,action,body,seat,auth,**kwargs)
        extension,selection = self.choices[seat]
        return self.raw(action,dict(body,extension=extension),seat,selection)

    def test_choice_without_gdt_switch_and_separate_users(self):
        old = self.choices["laptop"][1]
        answer = self.choose("laptop","201")
        self.assertFalse(answer["gdt_available"])
        self.assertEqual(self.raw("patient",dict(number="0233198877",patient_number=123,request_id=new_id()))[1]["error"]["code"],"gdt_unassigned")
        self.assertEqual(self.raw("desk",dict(extension="300"),"laptop",old)[0],409)
        self.assertEqual(self.raw("desk",dict(extension="201"),"second",answer["selection"])[0],409)
        for old in ({"client_id":"laptop"},{"source_extension":"300"}):
            self.assertEqual(self.raw("select-phone",dict(extension="201",**old))[0],400)
        self.assertEqual(self.raw("select-phone",dict(extension="300"),**{"X-Kienzlefon-Workplace":"laptop"})[0],400)
        self.assertEqual(self.raw("select-phone",dict(extension=300))[0],400)
        self.assertEqual(self.raw("select-phone",dict(extension="laptop"))[0],400)
        self.assertEqual(self.raw("select-phone",dict(extension="300"),**{"X-Kienzlefon-User":"freitext"})[0],403)
        self.assertEqual(self.raw("desk",dict(extension="201"),"laptop",answer["selection"],
                                  **{"X-Kienzlefon-Pbx-Id":"other"})[0],403)
        self.assertEqual(self.api("desk",dict(extension="201"))[1]["extension"],"201")
        status,job = self.api("dial",dict(target_type="internal",target="300",request_id=new_id()))
        self.assertEqual((status,job.get("state")),(200,"accepted"),job)
        self.assertEqual(self.actions[-1][1]["Channel"],"PJSIP/201")
        self.assertEqual(self.api("release-phone",{})[0],200)
        self.assertEqual(self.api("desk",{})[0],409)
        self.assertEqual(self.desk("second")["extension"],"300")

    def test_session_and_ownership(self):
        request = dict(target_type="external",target="02331999999",request_id=new_id())
        status,job = self.api("dial",request)
        self.assertEqual(status,200,job)
        self.assertEqual(self.actions[0][1]["Channel"],"Local/300@kzf-phone/n")
        self.assertIn("__KF3_CLI=4923311234",self.actions[0][1]["Variable"])
        self.assertEqual(self.desk("second")["calls"],[])
        self.assertEqual(self.desk("second")["requests"],[])
        self.assertEqual(self.api("request",dict(request_id=request["request_id"]),seat="second")[0],404)
        self.assertEqual(self.api("dial",request,seat="second")[0],409)
        self.start()
        self.assertEqual(self.api("dial",request)[1]["call_id"],job["call_id"])
        self.assertEqual(len(self.actions),1)
        for method,url,body in self.routes:
            self.assertNotIn("client_id",url)
            if method == "POST":
                self.assertEqual(set(body),{"pbx_id","request_id","extension","target","target_type"})

    def test_install_new_phone_in_fon_only_and_replace(self):
        phones = self.fon.config.directory.phones
        mobile = phones.pop("300")
        self.setup_link()
        def overview():
            self.calls.synced = time.monotonic()
            return [row["id"] for row in self.api("telephony/overview",auth=None)[1]["extensions"]]
        self.assertEqual(overview(),["201"])
        self.choose("me","201")
        self.assertEqual(self.raw("select-phone",dict(extension="300"),"me")[0],409)
        phones["300"] = replace(mobile, generation=secrets.token_hex(16))
        wait_for(lambda: "300" in overview())
        self.choose("me","300")
        self.assertEqual(self.desk("me")["label"],"Hausbesuch")
        old = self.choices["me"][1]
        # Even if the middleware missed the deletion, the same number is a different phone.
        phones["300"] = replace(phones["300"],generation=secrets.token_hex(16),label="Neu")
        wait_for(lambda: any(row["id"] == "300" and row["label"] == "Neu"
                             for row in self.api("telephony/overview",auth=None)[1]["extensions"]))
        self.assertEqual(self.raw("desk",dict(extension="300"),"me",old)[1]["error"]["code"],"phone_removed")
        self.choose("me","300")
        self.assertEqual(self.desk("me")["requests"],[])
        self.assertEqual(self.raw("desk",dict(extension="300"),"me",old)[0],409)
        phones.pop("300")
        wait_for(lambda: overview() == ["201"])
        self.assertEqual(self.api("desk",{},seat="me")[0],409)
        self.assertEqual(self.actions,[])

    def test_separate_routing_and_grant_revocation(self):
        def routing():
            status, data = self.api("/api/v2/extension-routing/access", auth=None,
                                    extra={"Authorization":"Bearer "+self.tokens["app"]})
            self.assertEqual(status,200,data)
            self.assertFalse({"client_ids","installation_id","clients"} & data.keys())
            return data["granted"]
        self.assertTrue(routing())
        self.choose("second","201")
        self.assertTrue(routing())
        cfg = self.fon.config
        row, = self.fon.links.overview(cfg)
        self.fon.links.administer(cfg,"approve",self.installation,row["revision"],
                                  self.scopes,directory_allowed=False)
        wait_for(lambda: not self.raw("capabilities",dict(abfrage="telefonie"))[1].get("permissions"))
        self.assertEqual(self.raw("select-phone",dict(extension="201"))[0],403)
        self.assertEqual(self.api("dial",dict(target="201",request_id=new_id()))[0],403)
        self.assertTrue(routing())
        self.assertEqual(self.actions,[])

    def test_read_only_and_reconnect(self):
        cfg = self.fon.config
        row, = self.fon.links.overview(cfg)
        self.fon.links.administer(cfg,"approve",self.installation,row["revision"],
                                  ["read","directory"],directory_allowed=True)
        wait_for(lambda: self.raw("capabilities",dict(abfrage="telefonie"))[1].get("permissions") == ["read"])
        self.assertTrue(all(not row["dial"] and not row["transfer_target"] and not row["click_to_dial_source"]
                            for row in self.desk()["extensions"]))
        self.assertEqual(self.api("dial",dict(request_id=new_id(),target="201"))[0],403)
        self.plant.connected = False
        wait_for(lambda: self.raw("capabilities",dict(abfrage="telefonie"))[1].get("directory_available") is False)
        self.assertEqual(self.api("desk",{})[0],503)
        self.plant.connected = True
        wait_for(lambda: self.raw("capabilities",dict(abfrage="telefonie"))[1].get("directory_available"))
        self.assertEqual(self.desk()["extension"],"300")
        self.assertEqual(self.actions,[])

    def test_stale_revision_and_known_external_number(self):
        # A stale POST may never be reissued after a revision change.
        phones = self.fon.config.directory.phones
        old = self.choices["laptop"][1]
        read = self.calls.handle
        def change_after_state(method, url, *args, **kwargs):
            reply = read(method,url,*args,**kwargs)
            if url == "state":
                phones["201"] = replace(phones["201"],label="Neu")
                self.calls.handle = read
            return reply
        self.calls.handle = change_after_state
        status,error = self.api("dial",dict(request_id=new_id(),target="201",target_type="internal"))
        self.assertEqual((status,error.get("error",{}).get("code")),(409,"revision_conflict"),error)
        wait_for(lambda: any(r["label"] == "Neu" for r in self.api("telephony/overview",auth=None)[1]["extensions"]))
        self.assertEqual(self.actions,[])
        self.assertEqual(self.raw("desk",dict(extension="300"),"laptop",old)[0],200)
        # This value is now explicitly provided by the caller, not obtained from the directory.
        typed = self.mobile
        self.mobile = "not-a-public-value"
        status,job = self.api("dial",dict(request_id=new_id(),target=typed,target_type="external"),seat="desk")
        self.mobile = typed
        self.assertEqual((status,job.get("state")),(200,"accepted"),job)
        self.assertEqual(self.actions[-1][1]["Channel"],"PJSIP/201")
        self.assertIn("__KF3_TARGET="+typed,self.actions[-1][1]["Variable"])
        self.assertIn("__KF3_TYPE=external",self.actions[-1][1]["Variable"])
        self.assertNotIn(typed,json.dumps(self.api("telephony/overview",auth=None)))

    def test_named_gdt_target_independent_from_300(self):
        self.config["clients"] = {"laptop":dict(label="GDT",extension="201",directory="gdt201")}
        self.config["telephony"]["extensions"] = {"201":"Empfang"}
        (self.root/"gdt"/"gdt201").mkdir(parents=True)
        self.start()
        self.assertEqual(self.desk()["extension"],"300")
        status,answer = self.raw("patient",dict(number="0233198877",patient_number=123,request_id=new_id()),
                                 **{"X-Kienzlefon-GDT-Extension":"201"})
        self.assertEqual(status,200,answer)
        self.assertTrue((self.root/"gdt"/"gdt201"/"AUFRUFi.gdt").is_file())
        self.assertEqual(answer["gdt_extension"],"201")
        self.assertEqual(self.desk()["extension"],"300")

    def test_install_migration_with_refusal_and_busy_line(self):
        self.setup_link(legacy=True)
        path = self.root/"middleware.json"
        def activate(answer, expected):
            self.calls.synced = time.monotonic()
            result = subprocess.run(["php",ROOT/"installer/control-v2.php","activate",path],input=answer+"\n",
                                    capture_output=True,text=True,timeout=18)
            self.assertEqual(result.returncode,expected,result.stderr)
        def mode():
            return self.fon.links.read(self.fon.config)["entries"][self.installation].get("directory_mode")
        caps = self.raw("capabilities",dict(abfrage="telefonie"))[1]
        self.assertEqual((caps["permissions"],caps["desk_available"]),([],False))
        self.assertEqual(self.raw("select-phone",dict(extension="300"))[0],403)
        self.assertFalse(self.routes)
        activate("nein",0)
        self.assertFalse(mode())
        self.plant.channels = lambda: {"busy":{}}
        activate("ja",4)
        self.assertFalse(mode())
        self.plant.channels = lambda: {}
        activate("ja",0)
        self.assertTrue(mode())
        wait_for(lambda: self.raw("capabilities",dict(abfrage="telefonie"))[1].get("permissions"))
        self.choose("laptop","300")

    def test_install_modern_pair(self):
        cfg = self.fon.config
        code = self.fon.links.issue(cfg,self.scopes,directory_allowed=True)
        raw,plan,token = self.root/"middleware.json", self.root/"setup.toml", self.root/"fon.token"
        raw.write_text(json.dumps(self.config))
        subprocess.run(["php",ROOT/"installer/configure.php","migrate",raw,plan],check=True,capture_output=True)
        master,slave = pty.openpty()
        try:
            import termios
            attrs = termios.tcgetattr(slave)
            attrs[3] &= ~termios.ECHO
            termios.tcsetattr(slave,termios.TCSANOW,attrs)
            os.write(master,("\n"+self.config["telephony_control"]["base_url"]+"\n127.0.0.1\n"+code+"\n").encode())
            result = subprocess.run(["php",ROOT/"installer/control-v2.php","prepare",plan,token,"","1"],
                                    stdin=slave,capture_output=True,text=True,timeout=20)
            self.assertNotIn(code,result.stderr)
            self.assertEqual(result.returncode,0,result.stderr)
        finally:
            os.close(master)
            os.close(slave)
        import tomllib
        self.config = tomllib.loads(plan.read_text())
        self.assertEqual(self.config["clients"],[])
        self.start()
        self.choose("laptop","300")
        self.assertEqual(self.desk()["extension"],"300")
