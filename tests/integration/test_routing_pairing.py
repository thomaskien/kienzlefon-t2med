"""Real Fon Control v2 HTTP service and PHP middleware, isolated queue inventory and SQLite."""
import hashlib
import json
import os
import secrets
import socket
import subprocess
import sys
import tempfile
import threading
import unittest
import urllib.error
import urllib.request
from dataclasses import replace
from pathlib import Path

from test_middleware import AMIServer, wait_for

ROOT = Path(__file__).resolve().parents[2]
FON = Path(os.environ.get("KIENZLEFON_SOURCE", ROOT.parent / "kienzlefon"))
ROUTING = "/api/v2/extension-routing"
SCOPE = ROUTING + "/access"


class QueuePlant:
    connected = True
    routing_generation = 0

    def __init__(self):
        self.members = {"normal": {}, "specialist": {}}

    def process_key(self):
        return "test-process"

    def ready(self, value):
        pass

    def inventory(self, _config):
        from kienzlefon.telephony_control import QueueInventory
        return QueueInventory({k: dict(v) for k, v in self.members.items()}, self.routing_generation)

    def change(self, _config, route, extension, penalty):
        if penalty is None:
            del self.members[route][extension]
        else:
            self.members[route][extension] = penalty
        self.routing_generation += 1


@unittest.skipUnless((FON/"kienzlefon/control_api.py").exists(), "Lokaler Fon-Quellbaum erforderlich")
class RoutingPairing(unittest.TestCase):
    def setUp(self):
        sys.path.insert(0, str(FON))
        self.addCleanup(sys.path.remove, str(FON))
        from kienzlefon.config import load_config
        from kienzlefon.telephony_control import Journal
        from kienzlefon.telephony_policy import Membership, RoutingPolicy

        from kienzlefon.control_api import ControlServer, ControlService, encode_credentials
        from kienzlefon import directory
        if not hasattr(ControlService, "routing_access"):
            self.skipTest("Lokaler Fon-Stand mit Rufgruppenvertrag v2 erforderlich")
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.pbx = "praxis-test"
        credentials = self.root/"identities.json"
        self.secrets = {}
        for role in ("link","app"):
            self.secrets[role] = secrets.token_hex(32)
            (self.root/role).write_text(self.secrets[role])
            (self.root/role).chmod(0o600)
        credentials.write_text(encode_credentials({"reader": secrets.token_hex(32)}))
        credentials.chmod(0o600)
        source = self.root/"fon.toml"
        source.write_text((FON/"config/kienzlefon.toml.example").read_text().replace("CHANGE_ME_MAIN_NUMBER","4923311234"))
        template = load_config(source)
        book = directory.initial(template, {"KFX_PHONE_IN_SIP_NUMBER":"4923311234"})
        book.phones.clear()
        book.phones["201"] = directory.Phone("201", "Empfang")
        book.phones["300"] = directory.Phone("300", "Hausbesuch", "external", mobile="01716543210", caller_id="main")
        groups = {number:{route:Membership(True, number=="201", True, True)
                          for route in ("normal","specialist")} for number in ("201","300")}
        config = replace(template, directory=book, routing_policy=RoutingPolicy(True, groups),
                         control_api=replace(template.control_api, enabled=True, port=0,
                                             pbx_id=self.pbx, credentials_file=credentials))
        self.plant = QueuePlant()
        self.fon = ControlService(config, Journal(self.root/"fon-journal"), self.plant)
        self.fon.calls = None
        self.fon.shared_link = {"source":"127.0.0.1"}
        self.installation, _ = self.fon.links.pair(config, {
            "code": self.fon.links.issue(config, ["routing"]),
            "token_sha256": hashlib.sha256(self.secrets["link"].encode()).hexdigest()})
        self.commands = []
        submit = self.fon.controller.submit
        def observed(cfg, identity, command):
            self.commands.append(dict(command))
            return submit(cfg, identity, command)
        self.fon.controller.submit = observed
        self.tick()
        server = ControlServer(self.fon)
        self.serve(server)
        ami = AMIServer()
        self.serve(ami)
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            middleware_port = sock.getsockname()[1]
        self.url = f"http://127.0.0.1:{middleware_port}"
        self.cfg = json.loads((ROOT/"config.example.json").read_text())
        self.cfg["http"].update(listen=f"127.0.0.1:{middleware_port}", public_url=self.url)
        self.cfg["ami"].update(port=ami.server_address[1], secret="mock", username="mock")
        self.cfg["fhir"]["database"] = str(self.root/"patients.sqlite")
        self.cfg["gdt"]["root"] = str(self.root/"gdt")
        self.cfg["clients"] = {}
        self.cfg["telephony"]["extensions"] = {}
        (self.root/"gdt").mkdir()
        self.cfg["telephony_control"].update(enabled=True, pbx_id=self.pbx, token_file=str(self.root/"link"),
            mode="unified", installation_id=self.installation, base_url=f"http://127.0.0.1:{server.server_port}",
            request_database=str(self.root/"mw-journal.sqlite"))
        self.cfg["app_access"].update(enabled=True, token_file=str(self.root/"app"), workplace_mode="selected", allowed_clients=[])
        self.log = open(self.root/"middleware.log","w+")
        self.addCleanup(self.log.close)
        self.process = None
        self.addCleanup(self.stop)
        self.start()

    def tick(self):
        self.fon.controller.refresh(self.fon.config)
        self.fon.epoch = self.fon.journal.load()["epoch"]

    def serve(self, server):
        threading.Thread(target=server.serve_forever,daemon=True).start()
        self.addCleanup(server.server_close)
        self.addCleanup(server.shutdown)

    def stop(self):
        if self.process and self.process.poll() is None:
            self.process.terminate()
            self.process.wait(timeout=5)

    def start(self):
        self.stop()
        path = self.root/"config.json"
        path.write_text(json.dumps(self.cfg))
        self.tick()
        self.process = subprocess.Popen(["php", ROOT/"bin/server.php", "--config="+str(path)],
                                        cwd=ROOT,stdout=self.log,stderr=self.log)
        def ready():
            try:
                return self.api("/api/v1/bootstrap",auth=False)[0] == 200
            except OSError:
                if self.process.poll() is not None:
                    self.log.seek(0)
                    self.fail(self.log.read())
                return False
        wait_for(ready)

    def api(self, path, body=None, seat=None, pbx=None, auth=True):
        headers = {"Content-Type":"application/json"}
        if auth:
            headers["Authorization"] = "Bearer "+self.secrets["app"]
        if seat:
            headers["X-Kienzlefon-Workplace"] = seat
        if pbx is not False:
            headers["X-Kienzlefon-Pbx-Id"] = pbx or self.pbx
        req = urllib.request.Request(self.url+path, headers=headers, data=json.dumps(body).encode() if body else None)
        try:
            with urllib.request.urlopen(req,timeout=5) as resp:
                return resp.status, json.load(resp)
        except urllib.error.HTTPError as resp:
            with resp:
                return resp.code, json.load(resp)

    def access(self):
        self.tick()
        status, data = self.api(SCOPE)
        self.assertEqual(status, 200, data)
        self.assertEqual((data["schema_version"], data["scope"], data["migration_required"]), (2,"installation",False))
        for forbidden in ("client_id","installation_id","workplace","01716543210"):
            self.assertNotIn(forbidden, json.dumps(data))
        return data

    def change(self, route="normal", member=True):
        intent = dict(extension="300", route=route, member=member)
        self.tick()
        status, response = self.api(ROUTING,intent)
        self.assertIn(status,[200,202],response)
        req = response["request"]
        self.assertNotIn("client_id",req)
        self.assertEqual(set(self.commands[-1]),set(intent)|{"request_id","expected_revision","expires_at","pbx_epoch"})
        self.assertEqual(req["request_id"],self.commands[-1]["request_id"])
        self.tick()
        path=ROUTING+"/requests/"+req["request_id"]
        status, data = self.api(path)
        self.assertEqual(status,200,data)
        self.assertEqual(data["request"]["state"],"applied",data)
        self.assertEqual("300" in self.plant.members[route],member)
        return path

    def test_routing_only_immediate_even_with_empty_or_restricted_old_lists(self):
        self.assertEqual(self.api(SCOPE,auth=False)[0],401)
        self.assertEqual(self.api(SCOPE,pbx="other")[0],403)
        self.assertEqual(self.api(SCOPE,pbx=False)[0],200)
        for previous in ([],["laptop"]):
            self.cfg["app_access"]["allowed_clients"]=previous
            self.start()
            access=self.access()
            self.assertTrue(access["granted"])
            self.assertTrue(access["routing_control"]["available"])
            for route in ("normal","specialist"):
                self.change(route,True)
                self.change(route,False)
        self.assertEqual(len(self.commands),8)

    def test_no_legacy_commands_invalid_data_or_other_pbx(self):
        intent=dict(extension="300",route="normal",member=True)
        for add in ({"client_id":"desk"},{"extension":300},{"member":1},{"route":"ROT"},
                    {"request_id":"1"},{"expires_at":"old"},{"expected_revision":"r1"}):
            self.assertEqual(self.api(ROUTING,dict(intent,**add))[0],400)
        for kwargs, status in ((dict(auth=False),401),(dict(seat="desk"),400),(dict(pbx=False),403),(dict(pbx="other"),403)):
            self.assertEqual(self.api(ROUTING,intent,**kwargs)[0],status)
        self.assertEqual(self.api("/api/v1/extension-routing",intent)[0],404)
        self.assertEqual(self.api("/api/v1/extension-routing/workplaces")[0],404)
        self.assertEqual(self.commands,[])

    def test_protections_and_result_revocation(self):
        intent=dict(extension="201",route="normal",member=False)
        self.assertEqual(self.api(ROUTING,intent)[1]["error"]["code"],"last_member")
        path=self.change()
        self.start()
        self.assertEqual(self.api(path,pbx="other")[0],403)
        self.assertEqual(self.api(path)[1]["request"]["state"],"applied")
        cfg=self.fon.config
        self.fon.links.administer(cfg,"approve",self.installation,None,web_changes={"permissions":{"routing":False}})
        self.assertFalse(self.access()["granted"])
        self.assertEqual(self.api(ROUTING,intent)[0],403)
        self.assertEqual(self.api(path)[0],403)
        self.assertEqual(len(self.commands),1)

    def test_uncertain_reply_recovered_by_id_after_middleware_restart(self):
        from kienzlefon.telephony_control import ControlError
        submit = self.fon.controller.submit

        def lose_after_acceptance(*args):
            submit(*args)
            raise ControlError("state_unavailable")

        self.fon.controller.submit = lose_after_acceptance
        self.tick()
        status, response = self.api(ROUTING, dict(extension="300", route="normal", member=True))
        self.assertEqual(status, 202, response)
        self.assertEqual(response["request"]["state"], "unknown")
        job = response["request"]["request_id"]
        self.assertEqual(self.commands[0]["request_id"], job)
        self.start()
        self.tick()
        path = ROUTING + "/requests/" + job
        for _ in range(2):
            status, result = self.api(path)
            self.assertEqual(status, 200, result)
            self.assertEqual(result["request"]["state"], "applied")
        self.assertIn("300", self.plant.members["normal"])
        self.assertEqual(len(self.commands), 1)

    def test_global_switch_and_direction(self):
        from kienzlefon.telephony_policy import Membership
        intent=dict(extension="300",route="normal",member=True)
        cfg=self.fon.config
        cfg.routing_policy.members["300"]["normal"]=Membership(True,False,False,True)
        self.tick()
        self.assertEqual(self.api(ROUTING,intent)[1]["error"]["code"],"admin_locked")
        path=self.change("specialist")
        self.fon.config=replace(cfg,routing_policy=replace(cfg.routing_policy,remote_enabled=False))
        self.assertFalse(self.access()["remote_enabled"])
        self.assertEqual(self.api(ROUTING,intent)[1]["error"]["code"],"global_disabled")
        self.assertEqual(self.api(path)[0],403)
        self.assertEqual(len(self.commands),1)
