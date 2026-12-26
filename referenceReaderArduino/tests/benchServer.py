#!/usr/bin/env python3
"""A small server for the bench, standing in for MakerHome (standards.md).

It answers the door reader's three calls over plain HTTP as MakerHome does, the unlock ask among the
checks, and takes any key. Its
state read gives the door's settings. Its page, at /, allows or refuses every card, unlocks and locks
the door, changes the settings, sends the hook, and sends a key to a board by POST /setUp. It is never
used at a door.

    python3 tests/benchServer.py --port 8080

Then open the page, give the board's address, and press Set up within the board's first hour.
"""

import argparse
import sys
import datetime
import html
import http.client
import json
import threading
import urllib.parse
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

CHECK = "/api/v1/access/check"
STATE = "/api/v1/integrationKeys/current"
HEALTH = "/api/v1/hardware/current/health"
SET_UP_PORT = 8437

PINS = ("lockPin", "greenLedPin", "redLedPin", "exitButtonPin")
LEVELS = ("lockOnLevel", "greenLedOnLevel", "redLedOnLevel")
NAMES = ("lockPin", "lockOnLevel", "greenLedPin", "greenLedOnLevel", "redLedPin", "redLedOnLevel", "exitButtonPin",
         "openSeconds")
SET_UP_ANSWERS = {204: "saved", 400: "the body could not be read", 403: "the board's first hour has passed",
                  422: "the key was refused, or the board could not reach the server"}


def settings_problem(settings):
    """What makes a set of settings wrong, as MakerHome and the board check it, or None."""
    used = set()
    for name in PINS:
        pin = settings[name]
        if pin is None:
            continue
        if not (4 <= pin <= 9 or 14 <= pin <= 19):
            return f"{name}: a pin is 4 to 9 or 14 to 19"
        if pin in used:
            return f"{name}: two names on one pin"
        used.add(pin)
    for name in LEVELS:
        if settings[name] not in ("high", "low"):
            return f"{name}: high or low"
    if not 1 <= settings["openSeconds"] <= 60:
        return "openSeconds: 1 to 60"
    return None


class Bench:
    """What the bench says, changed from its page."""

    def __init__(self):
        self.lock = threading.Lock()
        self.allow = True
        self.unlocked_until = None
        self.in_service = True
        self.reader_address = None
        self.hook_port = None
        self.version = None
        self.heartbeat = 30
        self.settings = {"lockPin": 5, "lockOnLevel": "high", "greenLedPin": None, "greenLedOnLevel": "low",
                         "redLedPin": None, "redLedOnLevel": "low", "exitButtonPin": None, "openSeconds": 5}
        self.message = ""


BENCH = Bench()


def moment(when):
    """A moment as MakerHome writes one, in UTC."""
    return when.strftime("%Y-%m-%dT%H:%M:%S.000000Z")


def now():
    return datetime.datetime.now(datetime.timezone.utc)


def send_hook():
    """Sends the hook to the address and port of the last health report, as MakerHome does."""
    with BENCH.lock:
        address, port = BENCH.reader_address, BENCH.hook_port
    if not address or not port:
        print("hook: no health report yet, so no address to send it to")
        return

    def post():
        body = json.dumps({"event": "hardware.changed", "fields": ["unlockedUntil"]})
        try:
            connection = http.client.HTTPConnection(address, port, timeout=2)
            connection.request("POST", "/hook", body, {"Content-Type": "application/json"})
            print(f"hook: sent to {address}:{port}, answered {connection.getresponse().status}")
            connection.close()
        except OSError as problem:
            print(f"hook: not sent to {address}:{port}: {problem}")

    threading.Thread(target=post, daemon=True).start()


def ask_board(board):
    """Asks a board by GET /setUp whether it is there and will take a key, as MakerHome does before it
    makes one. Answers None where it will, or what to say where it will not."""
    try:
        connection = http.client.HTTPConnection(board, SET_UP_PORT, timeout=5)
        connection.request("GET", "/setUp")
        status = connection.getresponse().status
        connection.close()
    except OSError:
        return f"{board}: no board answered"
    if status == 403:
        return f"{board}: past its first hour. Restart it"
    if status != 204:
        return f"{board} answered {status}, not an answer the board gives"
    return None


def send_set_up(board, key, server):
    """Asks the board first, then sends the key, the server and the settings by POST /setUp, as MakerHome
    does. Answers what the board said. The key itself is never printed."""
    refused = ask_board(board)
    if refused:
        print(f"set up: {refused}")
        return refused
    with BENCH.lock:
        body = json.dumps({"key": key, "server": server, "settings": BENCH.settings})
    try:
        connection = http.client.HTTPConnection(board, SET_UP_PORT, timeout=10)
        connection.request("POST", "/setUp", body, {"Content-Type": "application/json"})
        status = connection.getresponse().status
        connection.close()
        said = f"{board} answered {status}: {SET_UP_ANSWERS.get(status, 'not an answer the board gives')}"
    except OSError as problem:
        said = f"{board} did not answer: {problem}"
    print(f"set up: {said}")
    return said


class Handler(BaseHTTPRequestHandler):
    """HTTP/1.0: one answer, whole, with a Date line, and the connection closed after it."""

    protocol_version = "HTTP/1.0"
    server_version = "benchServer"
    sys_version = ""

    def answer(self, status, body=None):
        data = b"" if body is None else json.dumps(body).encode()
        self.send_response(status)
        if body is not None:
            self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def refuse(self, status, code):
        self.answer(status, {"error": {"code": code, "message": code}})

    def body(self):
        """The body, or None where the call gave no Content-Length."""
        length = self.headers.get("Content-Length")
        if length is None:
            return None
        return self.rfile.read(int(length))

    def keyed(self):
        """Any key is taken. The key itself is never printed."""
        if not self.headers.get("MH-Integration-Key"):
            self.refuse(401, "unauthenticated")
            return False
        return True

    def do_GET(self):
        path = urllib.parse.urlsplit(self.path).path
        if path == STATE:
            if not self.keyed():
                return
            with BENCH.lock:
                until = BENCH.unlocked_until
                if until and until <= now():
                    until = BENCH.unlocked_until = None
                state = {
                    "name": "Bench door",
                    "permissionsHeld": ["access.check"],
                    "heartbeatIntervalSeconds": BENCH.heartbeat,
                    "hardware": {
                        "id": "bench",
                        "state": "online",
                        "inService": BENCH.in_service,
                        "outOfServiceReason": "" if BENCH.in_service else "On the bench",
                        "unlockedUntil": moment(until) if until else None,
                        "settings": dict(BENCH.settings),
                    },
                }
            self.answer(200, state)
        elif path == "/":
            self.page()
        else:
            self.refuse(404, "notFound")

    def do_POST(self):
        path = urllib.parse.urlsplit(self.path).path
        body = self.body()
        if body is None:
            self.refuse(411, "lengthRequired")
            return
        if path == CHECK:
            if not self.keyed():
                return
            try:
                sent = json.loads(body)
                action = sent["action"]
                credential = sent["credential"] if action == "start" else None
                if action not in ("start", "unlock") or (action == "unlock" and len(sent) != 1):
                    raise ValueError(action)
            except (ValueError, KeyError, TypeError):
                self.refuse(400, "invalidArgument")
                return
            bare = {"allowed": False, "reason": "", "line1": "", "line2": "", "sessionId": "", "seconds": 0,
                    "missingAgreements": [], "unlockedUntil": None}
            if action == "unlock":
                # The unlock: whether the door is kept unlocked now, as the state read says it.
                with BENCH.lock:
                    until = BENCH.unlocked_until if BENCH.in_service else None
                held = bool(until and until > now())
                print(f"unlock asked: {'held until ' + moment(until) if held else 'locked'}")
                self.answer(200, {**bare, "allowed": held, "unlockedUntil": moment(until) if held else None})
                return
            with BENCH.lock:
                allowed = BENCH.allow and BENCH.in_service
            print(f"check: a card of {len(str(credential))} digits, {'allowed' if allowed else 'refused'}")
            # To legacy hardware MakerHome answers allowed alone, the other fields empty.
            self.answer(200, {**bare, "allowed": allowed})
        elif path.startswith("/bench/"):
            self.act(path[len("/bench/"):], urllib.parse.parse_qs(body.decode()))
        else:
            self.refuse(404, "notFound")

    def do_PUT(self):
        path = urllib.parse.urlsplit(self.path).path
        body = self.body()
        if body is None:
            self.refuse(411, "lengthRequired")
            return
        if path != HEALTH:
            self.refuse(404, "notFound")
            return
        if not self.keyed():
            return
        try:
            report = json.loads(body)
        except ValueError:
            self.refuse(400, "invalidArgument")
            return
        with BENCH.lock:
            BENCH.reader_address = self.client_address[0]
            BENCH.hook_port = report.get("hookPort")
            BENCH.version = report.get("version")
        print(f"health: version {BENCH.version}, hooks on port {BENCH.hook_port}, faults {report.get('faults')}")
        self.answer(204)

    def act(self, what, fields):
        def field(name):
            return (fields.get(name) or [""])[0].strip()

        if what == "setUp":
            said = send_set_up(field("board"), field("key"), field("server"))
            with BENCH.lock:
                BENCH.message = said
            self.see_page()
            return
        if what == "settings":
            try:
                settings = {}
                for name in NAMES:
                    value = field(name)
                    if name in PINS:
                        settings[name] = int(value) if value else None
                    elif name == "openSeconds":
                        settings[name] = int(value)
                    elif name in LEVELS:
                        settings[name] = value
                    else:
                        settings[name] = value or None
                problem = settings_problem(settings)
            except ValueError:
                problem = "a pin and openSeconds are whole numbers"
            with BENCH.lock:
                if problem:
                    BENCH.message = f"Settings not saved. {problem}"
                else:
                    BENCH.settings = settings
                    BENCH.message = "Settings saved. The board takes them at its next state read."
            if not problem:
                send_hook()
            self.see_page()
            return
        with BENCH.lock:
            if what == "allow":
                BENCH.allow = True
            elif what == "refuse":
                BENCH.allow = False
            elif what == "unlock":
                seconds = int((fields.get("seconds") or ["60"])[0])
                BENCH.unlocked_until = now() + datetime.timedelta(seconds=seconds)
            elif what == "lock":
                BENCH.unlocked_until = None
            elif what == "service":
                BENCH.in_service = not BENCH.in_service
            elif what != "hook":
                self.refuse(404, "notFound")
                return
        if what in ("unlock", "lock", "service", "hook"):
            send_hook()
        self.see_page()

    def see_page(self):
        self.send_response(303)
        self.send_header("Location", "/")
        self.send_header("Content-Length", "0")
        self.end_headers()

    def page(self):
        with BENCH.lock:
            settings = dict(BENCH.settings)
            message = BENCH.message
            board = BENCH.reader_address or ""
            until = BENCH.unlocked_until
            facts = [
                ("Cards", "allowed" if BENCH.allow else "refused"),
                ("Unlocked until", moment(until) if until and until > now() else "locked"),
                ("In service", "yes" if BENCH.in_service else "no"),
                ("Door reader", f"{BENCH.reader_address}, hooks on port {BENCH.hook_port}, version {BENCH.version}"
                 if BENCH.reader_address else "no health report yet"),
            ]
        rows = "".join(f"<tr><th>{html.escape(k)}</th><td>{html.escape(v)}</td></tr>" for k, v in facts)

        def button(action, label, extra=""):
            return f'<form method="post" action="/bench/{action}">{extra}<button>{label}</button></form>'

        def setting(name):
            value = settings[name]
            text = "" if value is None else str(value)
            return f'<tr><th><label for="{name}">{name}</label></th><td><input id="{name}" name="{name}" value="{html.escape(text)}"></td></tr>'

        settings_form = ('<form method="post" action="/bench/settings"><table>' + "".join(setting(n) for n in NAMES) +
                         "</table><p>An empty field is null.</p><button>Save settings</button></form>")
        here = f"http://{self.headers.get('Host') or 'this-computer:8080'}"
        set_up_form = (
            '<form method="post" action="/bench/setUp"><table>'
            f'<tr><th><label for="board">Board address</label></th><td><input id="board" name="board" value="{html.escape(board)}"></td></tr>'
            '<tr><th><label for="key">Key</label></th><td><input id="key" name="key" value="mhk_bench"></td></tr>'
            f'<tr><th><label for="server">Server, as the board reaches it</label></th><td><input id="server" name="server" value="{html.escape(here)}" size="32"></td></tr>'
            "</table><button>Set up</button></form>")
        shown = f"<p><strong>{html.escape(message)}</strong></p>" if message else ""

        page = f"""<!doctype html><html><head><meta charset="utf-8"><title>Bench server</title>
<style>body{{font-family:sans-serif;margin:2em}}form{{display:inline-block;margin:.3em}}th{{text-align:left;padding-right:1em}}</style>
</head><body><h1>Bench server</h1><p>Never used at a door.</p><table>{rows}</table><p>
{button("allow", "Allow cards")}{button("refuse", "Refuse cards")}
{button("unlock", "Unlock", '<input name="seconds" value="60" size="4"> seconds ')}{button("lock", "Lock")}
{button("service", "Out of service / in service")}
{button("hook", "Send the hook")}</p>{shown}
<h2>Settings</h2>{settings_form}
<h2>Set up a board</h2><p>Asks the board on its port {SET_UP_PORT} by GET /setUp whether it will take a key, then sends the key, this server and the settings by POST /setUp. The board takes it in the first hour after it starts.</p>{set_up_form}
</body></html>"""
        data = page.encode()
        self.send_response(200)
        self.send_header("Content-Type", "text/html; charset=utf-8")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)


def main():
    parser = argparse.ArgumentParser(description="A stand-in for MakerHome, for a door reader on the bench.")
    parser.add_argument("--bind", default="0.0.0.0", help="the address to listen on")
    parser.add_argument("--port", type=int, default=8080, help="the port to listen on")
    parser.add_argument("--heartbeat", type=int, default=30, help="heartbeatIntervalSeconds to give")
    options = parser.parse_args()
    sys.stdout.reconfigure(line_buffering=True)
    BENCH.heartbeat = options.heartbeat
    server = ThreadingHTTPServer((options.bind, options.port), Handler)
    print(f"bench server on http://{options.bind}:{options.port}/")
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        pass


if __name__ == "__main__":
    main()
