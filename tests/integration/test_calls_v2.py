"""Actual PHP middleware + current Kienzlefon HTTP server. No PBX, external calls or patient data."""
import hashlib
import json
import secrets
import socket
import subprocess
import sys
import tempfile
import threading
import time
import unittest
import urllib.error
import urllib.request
import uuid
from dataclasses import replace
from pathlib import Path

from test_middleware import AMIServer, wait_for
from test_routing_pairing import FON, ROOT, QueuePlant


def new_id():
    return str(uuid.uuid4())


class CallsV2:
    """Shared scenarios for the middleware and App proxy. Only DirectoryMode runs them here."""
    phone_key = "extension"
    def setUp(self):
        sys.path.insert(0, str(FON))
        self.addCleanup(sys.path.remove, str(FON))
        from kienzlefon import directory
        from kienzlefon.config import load_config
        from kienzlefon.control_api import ControlService, ControlServer, encode_credentials
        from kienzlefon.telephony_control import Journal
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.tokens = {}
        for role in ["reader", "app", "app.workplace", "app.lookup"]:
            token = self.tokens[role] = secrets.token_hex(32)
            (self.root/role).write_text(token)
            (self.root/role).chmod(0o600)
        digest = hashlib.sha256(self.tokens["reader"].encode()).hexdigest()
        (self.root/"v1.json").write_text(encode_credentials({"reader": digest}))
        (self.root/"v1.json").chmod(0o600)
        source = self.root/"fon.toml"
        source.write_text((FON/"config/kienzlefon.toml.example").read_text().replace("CHANGE_ME_MAIN_NUMBER", "4923311234"))
        cfg = load_config(source)
        book = directory.initial(cfg, {"KFX_PHONE_IN_SIP_NUMBER":"4923311234"})
        book.phones.clear()
        book.phones["201"] = directory.Phone("201", "Empfang")
        self.mobile = "01716543210"
        book.phones["300"] = directory.Phone("300", "Hausbesuch", "external", mobile=self.mobile,
                                             caller_id="main")
        cfg = replace(cfg, directory=book, control_api=replace(cfg.control_api, enabled=True,
                      credentials_file=self.root/"v1.json", pbx_id="praxis", port=0))
        self.actions = []
        plant = self.plant = QueuePlant()
        plant.sessions = 1
        plant._action = lambda action, **kw: self.actions.append((action, kw))
        plant.variable = lambda *a: "1"
        plant.bridge_members = lambda bridge: {uid for call in self.calls.calls.values()
                                              for uid, leg in call["legs"].items() if leg["bridge"] == bridge}
        self.fon = ControlService(cfg, Journal(self.root/"journal"), plant)
        self.calls = self.fon.calls
        self.calls.epoch = self.fon.epoch = new_id()
        self.calls.session = 1
        self.calls.synced = time.monotonic()
        self.routes = []
        self.lose = self.invalidate = False
        original = self.calls.handle

        def handle(method, path, query, body, *args, **kw):
            from urllib.parse import urlencode
            url = "/control/v2/" + path + "?" + urlencode(query, doseq=True)
            self.routes.append((method, url, body))
            if self.invalidate and "/events?" in url:
                self.invalidate = False
                return 409, {"error": {"code": "invalid_cursor"}}
            status, result = original(method, path, query, body, *args, **kw)
            if method == "POST" and self.lose:
                self.lose = False
                return 503, {"error": {"code":"state_unavailable"}}
            if "extensions" in result:
                result["extensions"][0]["private"] = self.mobile
            return status, result

        self.calls.handle = handle
        server = ControlServer(self.fon)
        self.ami = AMIServer()
        for service in [server, self.ami]:
            threading.Thread(target=service.serve_forever, daemon=True).start()
            self.addCleanup(service.server_close)
            self.addCleanup(service.shutdown)
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            port = sock.getsockname()[1]
        self.url = f"http://127.0.0.1:{port}"
        c = self.config = json.loads((ROOT/"config.example.json").read_text())
        c["http"].update(listen=f"127.0.0.1:{port}", public_url=self.url)
        c["ami"].update(port=self.ami.server_address[1], secret="mock")
        c["fhir"]["database"] = str(self.root/"patients.sqlite")
        # A local test phone book has one public peer, not the simulated mobile destination.
        subprocess.run(["php", "-r", r'''
            require "vendor/autoload.php";
            $config = json_decode($argv[1],true);
            (new Kienzlefon\PatientDirectory($config))->replace([['id'=>'a','patient_number'=>123,
                'first_name'=>'Lena','last_name'=>'Test','phones'=>['0233198877']]]);
        ''', json.dumps(c["fhir"])], cwd=ROOT, check=True)
        (self.root/"gdt").mkdir(exist_ok=True)  # Only the root is provisioned by the installer.
        c["gdt"]["root"] = str(self.root/"gdt")
        c["clients"] = {}
        c["telephony"].update(extensions={},inactive_extensions=["300"])
        c["telephony_control"].update(enabled=True, pbx_id="praxis", token_file=str(self.root/"reader"),
            base_url=f"http://127.0.0.1:{server.server_port}", request_database=str(self.root/"requests.sqlite"))
        c["app_access"].update(enabled=True,token_file=str(self.root/"app"))
        self.log = (self.root/"test.log").open("w+")
        self.addCleanup(self.log.close)
        self.process = None
        self.addCleanup(self.stop)

    def start(self):
        self.stop()
        config = self.root/"middleware.json"
        config.write_text(json.dumps(self.config))
        self.process = subprocess.Popen(["php", ROOT/"bin/server.php", "--config="+str(config)], cwd=ROOT,
                                        stdout=self.log, stderr=self.log)
        def ready():
            try:
                return self.api("bootstrap", auth=None)[0] == 200
            except OSError:
                if self.process.poll() is not None:
                    self.log.seek(0)
                    self.fail(self.log.read())
                return False
        wait_for(ready)

    def stop(self):
        if self.process and self.process.poll() is None:
            self.process.terminate()
            self.process.wait(timeout=5)

    def api(self, action, body=None, seat=None, auth="app.workplace", web_token=None, extra=None):
        headers = {"Content-Type":"application/json"}
        if auth:
            action = "practice/" + action
            headers["Authorization"] = "Bearer " + self.tokens[auth]
        if web_token:
            headers["X-Kienzlefon-Token"] = web_token
        if extra:
            headers.update(extra)
        path = action if action.startswith("/api/v2/") else "/api/v1/" + action
        req = urllib.request.Request(self.url + path, headers=headers,
                                     data=json.dumps(body).encode() if body else None)
        try:
            with urllib.request.urlopen(req, timeout=8) as resp:
                response = resp.status, resp.read().decode()
        except urllib.error.HTTPError as resp:
            with resp:
                response = resp.code, resp.read().decode()
        for secret in [self.mobile, *self.tokens.values(), "PJSIP/", "Local/"]:
            self.assertNotIn(secret, response[1])
        return response[0], json.loads(response[1])

    def desk(self, seat="laptop"):
        status, data = self.api("desk", {}, seat=seat)
        self.assertEqual(status, 200, data)
        return data

    def event(self, event, uid, **kw):
        self.calls.event(dict(event=event, channel=self.channels[uid], uniqueid=uid, linkedid=self.linked, **kw))

    def bridge(self, *members, bridge="b"):
        for uid in members:
            self.event("BridgeEnter", uid, bridgeuniqueid=bridge)

    def incoming(self, group="praxis"):
        self.linked = "root"
        self.channels = {"root":"PJSIP/provider-ab01", "phone":"Local/300@kzf-phone-0003;1", "desk":"PJSIP/201-ab12"}
        self.event("Newchannel", "root", calleridnum="0233198877")
        self.event("QueueCallerJoin", "root", queue=group)
        for uid in ("phone", "desk"):
            self.event("Newchannel", uid, channelstatedesc="Ringing", calleridnum=self.mobile)
        return self.desk()["calls"][0]["id"]

    def test_install_control_tls_enrollment_and_revoke(self):
        import os
        import pty
        import ssl
        import tomllib
        from kienzlefon.control_api import ControlServer
        from kienzlefon.control_link import RIGHTS, view
        self.stop()
        self.ami.actions.clear()
        cert, key = self.root/"cert.pem", self.root/"key.pem"
        subprocess.run(["openssl","req","-newkey","rsa:2048","-nodes","-x509","-days","1","-subj","/CN=fon",
                        "-keyout",key,"-out",cert], check=True, capture_output=True)
        pin = hashlib.sha256(ssl.PEM_cert_to_DER_cert(cert.read_text())).hexdigest()
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.load_cert_chain(cert,key)
        self.plant.channels = lambda: []
        self.fon.statistics.capture([], 1)
        cfg = self.fon.config
        server = ControlServer(self.fon,dict(bind="127.0.0.1",source="127.0.0.1",port=0),context)
        threading.Thread(target=server.serve_forever, daemon=True).start()
        self.addCleanup(server.server_close)
        self.addCleanup(server.shutdown)
        seen = []
        handler = server.RequestHandlerClass
        class Recorded(handler):
            def handle_one_request(inner):
                super().handle_one_request()
                if hasattr(inner, "path"):
                    seen.append(inner.path)
        server.RequestHandlerClass = Recorded
        base = f"https://127.0.0.1:{server.server_port}"
        code = self.fon.links.issue(cfg,list(RIGHTS),directory_allowed=True)
        plan = self.root/"config.toml"
        token = self.root/"fon.token"
        raw = self.root/"middleware.json"
        raw.write_text(json.dumps(self.config))
        subprocess.run(["php",ROOT/"installer/configure.php","migrate",raw,plan],check=True,capture_output=True)

        def enroll(pin_value, first):
            master, slave = pty.openpty()
            try:
                import termios
                attrs = termios.tcgetattr(slave)
                attrs[3] &= ~termios.ECHO
                termios.tcsetattr(slave,termios.TCSANOW,attrs)
                with subprocess.Popen(["php",ROOT/"installer/control-v2.php","prepare",plan,token,"","1"],
                                      stdin=slave,stdout=subprocess.PIPE,stderr=subprocess.STDOUT) as proc:
                    os.write(master, ("\n"+base+"\n127.0.0.1\n"+pin_value+"\n"+(code+"\n" if first else "\n")).encode())
                    output = proc.communicate(timeout=20)[0].decode()
                    self.assertNotIn(code,output)
                    self.assertNotIn(token.read_text().strip(),output)
                    return proc.returncode,output
            finally:
                os.close(master)
                os.close(slave)
        self.assertNotEqual(enroll("0"*64, True)[0],0)
        self.assertFalse(seen)
        secret = token.read_text().strip()
        self.assertEqual(token.stat().st_mode & 0o777,0o600)
        result,out = enroll(pin,True)
        self.assertEqual(result,0,out + repr(seen))
        self.assertNotIn(code,plan.read_text())
        self.assertNotIn(secret,plan.read_text())
        self.assertEqual(token.read_text().strip(),secret)
        self.assertEqual(seen.count("/control/v2/pair"),1)
        self.config = tomllib.loads(plan.read_text())
        self.assertEqual(self.config["ami"]["secret"],"")
        self.assertNotIn("calls_token_file",self.config["telephony_control"])
        self.assertEqual(self.config["telephony_control"]["source_ip"],"127.0.0.1")
        self.assertNotIn("0.0.0.0",self.config["http"]["listen"])
        self.assertEqual(enroll(pin,False)[0],0)
        self.assertEqual(seen.count("/control/v2/pair"),1)
        def idle():
            check = subprocess.run(["php", ROOT/"bin/check-connections.php", "--config="+str(plan), "--idle"],
                                   capture_output=True, timeout=15)
            return check.returncode
        self.plant.channels = lambda: ["fax"]
        self.assertEqual(idle(),4)
        self.plant.channels = lambda: []
        self.assertEqual(idle(),0)
        self.calls.synced = time.monotonic()
        self.start()
        def available():
            return self.raw("capabilities",{"abfrage":"telefonie"})[1].get("directory_available")
        wait_for(available)
        self.choose("laptop","300")
        self.assertEqual(self.desk()["extension"],"300")
        status,data = self.api("telephony/overview",auth=None)
        self.assertEqual(status,200)
        self.assertEqual(data["call_statistics"]["today"]["incoming_calls"],0)
        self.assertNotIn(self.mobile,json.dumps(data))
        self.assertNotIn(secret,json.dumps(data))
        status,data = self.api("dial",dict(request_id=new_id(),number="02331999999"))
        self.assertEqual((status,data.get("state")),(200,"accepted"),data)
        self.assertEqual(self.actions[0][1]["Channel"],"Local/300@kzf-phone/n")
        identifier = self.config["telephony_control"]["installation_id"]
        entry = self.fon.links.read(cfg)["entries"][identifier]
        self.fon.links.administer(cfg,"block",identifier,view(cfg,identifier,entry)["revision"])
        wait_for(lambda:not available())
        self.assertNotEqual(self.api("desk",{})[0],200)
        self.assertEqual(self.api("telephony/overview",auth=None)[1]["extensions"],[])
        self.calls.synced = time.monotonic()
        self.fon.links.administer(cfg,"unblock",identifier,view(cfg,identifier,entry)["revision"])
        wait_for(available)
        self.assertEqual(self.desk()["extension"],"300")
        entry = self.fon.links.read(cfg)["entries"][identifier]
        self.fon.links.administer(cfg,"revoke",identifier,view(cfg,identifier,entry)["revision"])
        wait_for(lambda:not available())
        self.assertEqual(idle(),4)
        self.assertFalse(self.ami.actions)
        self.assertTrue(all(path.startswith("/control/v2/") for path in seen))
        self.assertTrue({"/control/v2/plant/state","/control/v2/statistics","/control/v2/occupancy",
                         "/control/v2/routing/access","/control/v2/directory"}.issubset(seen))
        self.log.flush()
        self.log.seek(0)
        log = self.log.read()
        for value in (self.mobile,secret,code):
            self.assertNotIn(value,log)

    def test_scoped_state_dial_and_bridge(self):
        for auth in ("app.lookup","app"):
            self.assertEqual(CallsV2.api(self,"desk", {"extension":"300"}, auth=auth)[0],401)
        self.assertEqual(self.raw("desk", {"extension":"300"}, **{"X-Kienzlefon-Pbx-Id":"other"})[0],403)
        self.assertEqual(self.raw("desk", {"client_id":"laptop"}, **{"X-Kienzlefon-Workplace":"laptop"})[0],400)
        view = self.desk()
        self.assertEqual((view["extension"],view["label"],view["calls"]), ("300","Hausbesuch",[]))
        body = dict(request_id=new_id(),number="02331999999")
        self.assertEqual(self.api("dial",dict(body, source_extension="201"))[0],400)
        status, result = self.api("dial", body)
        self.assertEqual((status,result["state"]),(200,"accepted"))
        self.assertEqual(self.api("dial", body)[1]["call_id"], result["call_id"])
        self.assertEqual(self.api("dial",dict(body,number="02331999998"))[0],409)
        self.assertEqual(len(self.actions),1)
        self.assertEqual(self.actions[0][1]["Channel"],"Local/300@kzf-phone/n")
        self.assertEqual(self.actions[0][1]["CallerID"],"4923311234")
        self.linked = "kf3-"+result["call_id"]
        self.channels = {self.linked:"Local/300@kzf-phone-0001;1","target":"Local/02331999999@kzf-out-0002;1"}
        def phase():
            return self.desk()["outgoing"][0]["phase"]
        self.assertEqual(phase(),"dialing_employee")
        self.event("Newchannel",self.linked,calleridnum=self.mobile,channelstatedesc="Ringing")
        self.assertEqual(phase(),"ringing_extension")
        self.event("Newstate",self.linked,channelstatedesc="Up")
        self.assertEqual(phase(),"employee_answered")
        self.event("UserEvent",self.linked,userevent="KF3Stage",callref=result["call_id"],phase="answered")
        self.event("Newchannel","target",channelstatedesc="Ringing")
        self.assertEqual(phase(),"ringing_target")
        self.event("Newstate","target",channelstatedesc="Up")
        self.bridge("target")
        self.assertEqual(phase(),"target_answered")
        self.bridge(self.linked)
        self.assertEqual(phase(),"connected")
        self.assertEqual(self.desk()["calls"][0]["allowed_actions"],["blind","attended"])
        self.assertEqual(self.api("telephony",auth=None)[1]["calls"],[])
        self.assertTrue(all(item["Action"] in ("Login","Ping") for item in self.ami.actions))
        self.assertNotIn(b"02331999999", (self.root/"requests.sqlite").read_bytes())

    def test_group_blind(self):
        cid = self.incoming(self.fon.config.special_queue.name)
        self.assertEqual(uuid.UUID(cid).version,5)
        self.assertEqual(self.desk()["calls"][0]["group"],"specialist")
        self.bridge("root","desk")
        lost = self.desk()
        self.assertFalse(lost["calls"])
        self.assertTrue(any(e["reason"]=="answered_elsewhere" for e in lost["events"]))
        winner = self.desk("desk")["calls"][0]
        self.assertEqual(winner["number"],"0233198877")
        self.assertEqual(winner["treffer"][0]["patientennummer"],123)
        self.assertNotIn("patients", winner)
        cmd = dict(request_id=new_id(),call_id=cid,target_type="internal",target="300",mode="blind")
        self.assertIn(self.api("transfer",cmd)[0],(400,409))
        cmd.update(request_id=new_id())
        status, result = self.api("transfer",cmd,seat="desk")
        self.assertEqual(status,200,result)
        self.assertEqual(self.desk("desk")["transfers"][0]["phase"],"transferred")
        self.assertEqual(self.actions[-1][0],"BlindTransfer")
        self.assertEqual(self.actions[-1][1]["Exten"],"300")
        for phase in ["dialing_target","returning","priority_queue"]:
            self.event("UserEvent","desk",userevent="KF3Stage",callref=cid,transferref=result["transfer_id"],phase=phase)
            self.assertEqual(self.desk("desk")["transfers"][0]["phase"],phase)

    def test_attended(self):
        cid = self.incoming()
        self.bridge("root","phone")
        self.assertEqual(self.desk()["calls"][0]["state"],"connected")
        for action in ["cancel","complete"]:
            cmd = dict(request_id=new_id(),call_id=cid,target_type="internal",target="201",mode="attended")
            status,result = self.api("transfer",cmd)
            self.assertEqual(status,200,result)
            tid = result["transfer_id"]
            self.assertNotEqual(tid,cmd["request_id"])
            end = dict(transfer_id=tid,request_id=new_id())
            self.assertEqual(self.api("complete",end)[0],409)
            self.event("BridgeLeave","phone",bridgeuniqueid="b")
            self.channels[tid] = "PJSIP/201-cc01"
            self.event("Newchannel",tid)
            self.bridge("phone",tid,bridge="consult")
            transfer = next(t for t in self.desk()["transfers"] if t["transfer_id"] == tid)
            self.assertTrue(transfer["can_complete"] and transfer["can_cancel"],transfer)
            self.assertEqual(self.desk("second")["calls"][0]["allowed_actions"],[])
            self.assertEqual(self.api("cancel",dict(end, request_id=new_id()),seat="second")[0],409)
            end["request_id"] = new_id()
            self.assertEqual(self.api(action,end)[1]["state"],"accepted")
            self.assertEqual(set([r[2] for r in self.routes if r[0]=="POST"][-1]),
                             {"pbx_id","extension","request_id"})
            self.event("BridgeLeave","phone",bridgeuniqueid="consult")
            self.event("BridgeLeave",tid,bridgeuniqueid="consult")
            if action == "cancel":
                self.event("Hangup",tid,cause="16")
                self.bridge("phone")
                self.assertEqual(self.desk()["calls"][0]["phase"],"returned")
            else:
                self.bridge(tid)
                final = self.desk()
                self.assertEqual(final["calls"],[])
                self.assertEqual(next(t for t in final["transfers"] if t["transfer_id"] == tid)["phase"],"target_connected")

    def test_lost_reply(self):
        self.lose = True
        body = dict(number="02331999999",request_id=new_id())
        self.assertEqual(self.api("dial",body)[1]["state"],"unknown")
        self.start()
        self.assertEqual(self.desk()["requests"][0]["state"],"accepted")
        result = self.api("dial",body)[1]
        self.assertEqual(result["state"],"accepted")
        self.assertEqual(len([r for r in self.routes if r[0]=="POST"]),1)
        self.assertEqual(self.api("request", {"request_id":body["request_id"]})[1]["state"],"accepted")
        self.calls.event(dict(event="OriginateResponse",channelid="kf3-"+result["call_id"],response="Failure",reason="3"))
        final = self.desk()["outgoing"][0]
        self.assertEqual((final["phase"],final["reason"]),("failed","no_answer"))
        self.assertEqual(len(self.actions),1)
        self.invalidate = True
        self.assertTrue(self.desk()["available"])
        self.plant.connected = False
        self.assertFalse(self.desk()["available"])
        self.assertEqual(self.api("dial",dict(body,request_id=new_id()))[0],503)
        self.assertEqual(len(self.actions),1)

    def test_both_directions(self):
        cid = self.incoming()
        self.bridge("root","phone")
        body = dict(call_id=cid,request_id=new_id(),mode="blind",target_type="internal",target="201")
        self.assertEqual(self.api("transfer",body)[0],200)
        self.assertTrue(self.actions[-1][1]["Channel"].startswith("Local/300@"))
        self.event("BridgeLeave","phone",bridgeuniqueid="b")
        self.event("Hangup","phone",cause="16")
        self.channels["recipient"] = "PJSIP/201-aa23"
        self.event("Newchannel","recipient")
        self.bridge("recipient")
        self.assertEqual(self.desk("desk")["calls"][0]["phase"],"target_connected")
        body.update(target="300",request_id=new_id(),mode="attended")
        status, response = self.api("transfer",body,seat="desk")
        self.assertEqual(status,200,response)
        self.assertEqual(self.actions[-1][0],"Atxfer")
        self.assertEqual(self.actions[-1][1]["Exten"],"300")
        self.event("BridgeLeave","recipient",bridgeuniqueid="b")
        self.channels["second"] = "Local/300@kzf-phone-00aa;1"
        self.event("Newchannel","second",channelstatedesc="Ringing")
        self.assertEqual(self.desk()["calls"][0]["state"],"ringing")
        self.bridge("recipient","second",bridge="next")
        self.assertTrue(self.desk("desk")["transfers"][0]["can_complete"])
        self.assertFalse(self.desk()["calls"][0]["allowed_actions"])

    def test_busy(self):
        for cause, reason in [("21","rejected"), ("17","busy"), ("34","no_capacity")]:
            cmd = dict(target_type="external",target="02331999999",request_id=new_id())
            status, result = self.api("dial",cmd)
            self.assertEqual(status,200,result)
            self.linked = "kf3-"+result["call_id"]
            self.channels = {self.linked:"Local/300@kzf-phone-0123;1"}
            self.event("Newchannel",self.linked,channelstatedesc="Ringing")
            self.assertEqual(self.api("dial", dict(cmd,request_id=new_id()))[0],409)
            self.event("Hangup",self.linked,cause=cause)
            outgoing = self.desk()["outgoing"][-1]
            self.assertEqual((outgoing["phase"],outgoing["reason"]),("failed",reason))
        self.assertEqual(len(self.actions),3)

    def test_internal_target_read_only_monitor_and_cursor(self):
        self.desk()
        bootstrap = self.api("bootstrap",auth=None)[1]
        self.assertEqual(bootstrap["clients"],[])
        token = bootstrap["token"]
        display = self.api("telephony",auth=None)[1]
        self.assertFalse(display["stale"])
        self.assertEqual(display["calls"],[])
        self.assertEqual([row["id"] for row in display["extensions"]],["201","300"])
        cmd = dict(number="300",request_id=new_id())
        self.assertEqual(self.api("calls",cmd,auth=None,web_token=token)[0],403)
        self.assertEqual(self.api("dial",cmd,seat="desk")[1]["state"],"accepted")
        self.assertEqual([r[2]["target_type"] for r in self.routes if r[0]=="POST"],["internal"])
        hidden = self.desk()
        self.assertEqual(hidden["events"],[])
        self.assertGreater(hidden["event_seq"],0)
        self.desk()
        self.assertTrue(any(f"after={hidden['event_seq']}" in r[1] for r in self.routes))
        self.calls.epoch = self.fon.epoch = new_id()
        wait_for(lambda: self.api("desk",{})[1].get("pbx_epoch") == self.calls.epoch)
        self.assertEqual(len(self.actions),1)
