"""License client for apps that are not WordPress plugins: a starting point to copy.

One file, Python 3.9 or later, needs only the "cryptography" package. Put it in your
app next to the cielo-license.json from your store (Licenses > Integrate), and see
docs/APPS.md for how to use it and what to change.

    lic = License("cielo-license.json", version="1.0.0", state_file=path, install=machine_id("acme-notes"))
    lic.start()                          # checks in the background, about every 12 hours
    if lic.allowed("export-pdf"): ...    # reads the saved answer; never waits
    lic.activate(email, key)             # when the user clicks Activate; key may be an offline key
    path = lic.download_update("windows-x64", folder)

Only what the store has signed is believed. When the store can't be reached, the
last signed answer stays in force. An offline key ("CIELO1.…", server 1.4.8) is such
a statement too, for computers that never reach the store.
"""
import base64
import binascii
import calendar
import hashlib
import json
import os
import random
import re
import subprocess
import sys
import tempfile
import threading
import time
import urllib.error
import urllib.request
import uuid

from cryptography.exceptions import InvalidSignature
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PublicKey

HOUR, DAY = 3600, 86400
EVERY = 12 * HOUR           # how often to ask the store
SKEW = DAY                  # how far a signed answer may be from this computer's clock
UNREACHED = 7 * DAY         # a new install works fully for this long without the store
FIELDS = ["status", "expires", "updates_end", "new_version", "package", "package_sha256", "includes"]
FIELDS_2 = FIELDS + ["offers", "unlicensed", "buy_url", "features"]
FIELDS_3 = FIELDS_2 + ["terms"]
SIGNATURES = {1: ("signature", FIELDS), 2: ("signature2", FIELDS_2), 3: ("signature3", FIELDS_3)}


class LicenseError(Exception):
    """What went wrong, as a status: "unreachable", "rate_limited", or the store's refusal."""

    def __init__(self, status, answer=None):
        super().__init__(status)
        self.status, self.answer = status, answer or {}


# ---------- Which installation this is ----------

def machine_id(product):
    """A lasting id for this computer, such as "3f9a0c1d2e4b5a69.device": a hash of the
    system's own id and the product, so the system's id never leaves the computer.
    "" when the system has none (some containers): then set one yourself."""
    raw = ""
    try:
        if sys.platform == "win32":
            import winreg
            with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE, r"SOFTWARE\Microsoft\Cryptography", 0,
                                winreg.KEY_READ | winreg.KEY_WOW64_64KEY) as k:
                raw = winreg.QueryValueEx(k, "MachineGuid")[0]
        elif sys.platform == "darwin":
            out = subprocess.run(["/usr/sbin/ioreg", "-rd1", "-c", "IOPlatformExpertDevice"],
                                 capture_output=True, text=True, timeout=5).stdout
            found = re.search(r'"IOPlatformUUID" = "([^"]+)"', out)
            raw = found.group(1) if found else ""
        else:
            with open("/etc/machine-id") as f:
                raw = f.read().strip()
    except (OSError, subprocess.SubprocessError):
        pass
    return hashlib.sha256((product + "|" + raw).encode()).hexdigest()[:16] + ".device" if raw else ""


def random_id():
    """An id for one installation, to make once and keep in the app's own settings."""
    return uuid.uuid4().hex[:16] + ".device"


# ---------- Small helpers ----------

def _text(value):
    """A field the way the store signs it."""
    if isinstance(value, bool):
        return "1" if value else ""
    return "" if value is None or isinstance(value, (dict, list)) else str(value)


def _end_of(day):
    """The last second (UTC) of a YYYY-MM-DD day; 0 for "" and "lifetime"."""
    return calendar.timegm(time.strptime(day, "%Y-%m-%d")) + DAY - 1 if re.fullmatch(r"\d{4}-\d\d-\d\d", day or "") else 0


def newer(a, b):
    """Whether version a is newer than b: 1.3.0-beta.1 < 1.3.0-rc.1 < 1.3.0 < 1.10.0."""
    def parts(v):
        main, _, pre = v.lstrip("v").partition("-")
        numbers = [int(n) for n in re.findall(r"\d+", main)]
        while numbers and numbers[-1] == 0:
            numbers.pop()  # 1.2 is 1.2.0
        return numbers, not pre, [(0, int(p), "") if p.isdigit() else (1, 0, p) for p in pre.split(".")]
    return parts(a) > parts(b)


def _https(url):
    return url if isinstance(url, str) and url.startswith("https://") else ""


class License:
    def __init__(self, config, version, state_file, install):
        """config: the store's cielo-license.json. install: this installation's id (its "domain")."""
        with open(config, encoding="utf-8") as f:
            config = json.load(f)
        self.product, self.version, self.path = config["slug"], version, state_file
        self.own_servers, self.own_keys = config["client"]["servers"], config["client"]["public_keys"]
        self.default_features = config.get("features", "full")  # for an install that never reached the store
        self.install = re.sub(r"^www\.", "", install.strip().lower())
        if not re.fullmatch(r"[a-z0-9.\-]{1,253}(:\d+)?", self.install):
            raise ValueError("install must be a host name: letters, digits, dots and hyphens")
        self.agent = "%s/%s" % (self.product, version)
        self.lock = threading.RLock()
        self.state = self.load()

    # ---------- Saved state ----------

    def load(self):
        try:
            with open(self.path, encoding="utf-8") as f:
                state = json.load(f)
        except (OSError, ValueError):
            state = {}
        return state if isinstance(state, dict) else {}

    def save(self):
        """Whole file or nothing, readable by this user only: it holds the key."""
        folder = os.path.dirname(os.path.abspath(self.path))
        os.makedirs(folder, exist_ok=True)
        fd, temp = tempfile.mkstemp(dir=folder)  # made with mode 0600
        with os.fdopen(fd, "w", encoding="utf-8") as f:
            json.dump(self.state, f)
        os.replace(temp, self.path)

    # ---------- Offline keys (docs/API.md, "Offline keys") ----------

    def read_offline(self, text):
        """(status, contents) of an offline key: valid, expired, ended (its own last day is over),
        wrong_computer, wrong_plugin, clock or invalid. Nothing in it counts before the signature does."""
        parts = "".join(str(text).split()).split(".")  # emails wrap long lines
        if len(parts) != 3 or parts[0] != "CIELO1":
            return "invalid", {}
        try:
            payload, sig = (base64.b64decode(p + "=" * (-len(p) % 4), altchars=b"-_", validate=True) for p in parts[1:])
            data = json.loads(payload)
            public = base64.b64decode(self.all_keys()[data["kid"]], validate=True)
            Ed25519PublicKey.from_public_bytes(public).verify(sig, b"cls-key-v1\n" + parts[1].encode("ascii"))
        except (InvalidSignature, KeyError, TypeError, ValueError):
            return "invalid", {}
        now = time.time()
        if data.get("v") != 1:
            return "invalid", {}
        if data["product"] not in (self.product, "all-access"):
            return "wrong_plugin", data
        if data["site"] not in ("", self.install):
            return "wrong_computer", data
        if now < data["issued"] - DAY:
            return "clock", data
        if data["until"] and now > _end_of(data["until"]):
            return "ended", data
        if data["expires"] != "lifetime" and now > _end_of(data["expires"]):
            return "expired", data
        return "valid", data

    def license(self):
        """The license in force here: the offline key, checked again each time, or the last signed answer. {} for none."""
        s = self.state
        if s.get("offline"):
            status, data = self.read_offline(s["offline"])
            if status in ("valid", "expired", "ended", "clock"):
                return {"key": data["key"], "email": data["email"], "status": status, "expires": data["expires"],
                        "until": data["until"], "includes": data["includes"].split(","), "offline": True}
        if s.get("key") and s.get("site") == self.install:  # a copy of the files elsewhere is not licensed
            return {f: s.get(f, "") for f in ("key", "email", "status", "expires", "includes")}
        return {}

    # ---------- What the app asks (saved answers only; never waits) ----------

    def is_active(self):
        """Whether this installation holds a valid license."""
        lic = self.license()
        end = _end_of(lic.get("expires"))
        return lic.get("status") == "valid" and (not end or time.time() <= end)

    def includes(self, what):
        """Whether the license's plan includes something: updates, templates, addons, support, or your own."""
        return self.is_active() and what in self.license()["includes"]

    def terms(self):
        return self.state.get("terms") or {}

    def closed(self):
        closing = self.terms().get("closing") or {}
        return closing if closing.get("at", 0) and closing["at"] <= time.time() else None

    def grace_ends(self):
        end, days = _end_of(self.license().get("expires")), self.terms().get("grace", 0)
        return end + days * DAY if end and days else 0

    def standing(self):
        """closed, licensed, trial, grace, ended, trial_ended, new, unreached or unlicensed."""
        s, now = self.state, time.time()
        if self.closed():
            return "closed"
        if self.is_active():
            return "licensed"
        trial = self.terms().get("trial_ends", 0)
        if trial > now:
            return "trial"
        if self.license().get("status") in ("valid", "expired", "ended"):
            return "grace" if self.grace_ends() > now else "ended"
        if trial:
            return "trial_ended"
        if not s.get("heard"):
            return "unreached" if s.get("failed") and now - s["failed"] > UNREACHED else "new"
        return "unlicensed"

    def allowed(self, feature):
        """Whether a premium feature may be used now. Ask where it is shown and where it runs."""
        standing, terms = self.standing(), self.terms()
        if standing == "closed":
            return self.closed().get("state") != "unusable"
        if feature in terms.get("free", []):
            return True
        if standing == "unreached":
            return self.default_features != "licensed"
        if terms.get("features", self.state.get("features", self.default_features)) != "licensed" or standing in ("trial", "new"):
            return True
        if standing in ("ended", "trial_ended") and terms.get("ended") == "full":
            return True
        kind = feature if feature in ("templates", "addons") else ""  # what plans sell apart
        if standing == "grace":
            return not kind or kind in self.license()["includes"]
        return self.includes(kind) if kind else self.is_active()

    def screen(self):
        """What a license screen needs, from the last signed answer."""
        s, terms, lic = self.state, self.terms(), self.license()
        return {
            "standing": self.standing(), "status": lic.get("status", ""), "email": lic.get("email", ""),
            "expires": lic.get("expires", ""), "offline": lic.get("offline", False),
            "offline_until": lic.get("until", ""), "install": self.install, "notice": s.get("notice", ""),
            "trial_ends": terms.get("trial_ends", 0), "grace_ends": self.grace_ends(),
            "free_offered": "free" in s.get("offers", []), "plans": terms.get("plans", []),
            "buy_url": s.get("buy_url", ""), "account": terms.get("account", ""),
            "terms": terms.get("text", ""), "closing": terms.get("closing"),
            "new_version": s.get("new_version", "") if newer(s.get("new_version") or "0", self.version) else "",
            "unreachable_30_days": bool(s.get("failed") and time.time() - s["failed"] > 30 * DAY and not self.closed() and not lic.get("offline")),
        }

    # ---------- Talking to the store ----------

    def servers(self):
        """Where to ask, in order: where the store moved to, its signed list, then the built-in ones."""
        now = time.time()
        moved = [m["url"] for m in reversed(self.state.get("moves", [])) if m["at"] <= now]
        listed = [u for u in self.terms().get("servers", [])[:6] if _https(u)]
        return list(dict.fromkeys(u.rstrip("/") + "/" for u in moved + listed + self.own_servers))

    def all_keys(self):
        """Every key the app trusts, for offline keys: those made before a move stay good."""
        keys = dict(self.own_keys)
        for m in self.state.get("moves", []):
            if m["at"] <= time.time():
                keys.update(m["keys"])
        return keys

    def key_for(self, kid, ts):
        keys, now = dict(self.own_keys), time.time()
        for m in self.state.get("moves", []):
            if m["keys"] and m["at"] <= ts and m["at"] <= now:
                keys.pop(m["old"], None)
                keys.update(m["keys"])
        return keys.get(kid)

    def signed(self, action, answer, version=1):
        """Whether the store signed this answer, for this call, product and installation, just now."""
        name, fields = SIGNATURES[version]
        sig = answer.get(name)
        try:
            ts = int(sig["ts"])
            public = base64.b64decode(self.key_for(str(sig["kid"]), ts) or "", validate=True)
            if sig["site"] != self.install or abs(time.time() - ts) > SKEW or len(public) != 32:
                return False
            lines = ["cls-sig-v%d" % version, action, self.install, self.product]
            lines += [_text(answer.get(f)) for f in fields] + [str(ts)]
            Ed25519PublicKey.from_public_bytes(public).verify(
                base64.b64decode(sig["sig"], validate=True), "\n".join(lines).encode("utf-8"))
            return True
        except (InvalidSignature, KeyError, TypeError, ValueError, binascii.Error):
            return False

    def post(self, url, body, timeout=10):
        """The JSON answer, or None when this address can't be reached."""
        request = urllib.request.Request(url, json.dumps(body).encode(), {
            "Content-Type": "application/json", "Accept": "application/json", "User-Agent": self.agent})
        try:
            with urllib.request.urlopen(request, timeout=timeout) as r:
                answer = json.loads(r.read(1 << 20))
        except urllib.error.HTTPError as e:
            if e.code >= 500:
                return None
            try:
                answer = json.loads(e.read(1 << 20))  # 429 rate_limited is an answer too
            except (OSError, ValueError):
                return None
        except (OSError, ValueError):
            return None
        return answer if isinstance(answer, dict) and answer.get("status") else None

    def body(self, key="", email=""):
        return {"license_key": key, "email": email, "domain": self.install,
                "plugin": self.product, "version": self.version}

    def call(self, action, key="", email="", **extra):
        """A signed answer from the first address that gives one. Raises LicenseError."""
        for server in self.servers():
            answer = self.post(server + action, dict(self.body(key, email), **extra))
            if answer is None or not self.signed(action, answer):
                continue  # down, or not our store: the next address
            if answer["status"] == "rate_limited":
                raise LicenseError("rate_limited", answer)
            self.keep(action, answer)
            if key and answer["status"] != "email_mismatch":
                self.state["answered"] = [key, int(answer["signature"]["ts"])]  # newer than any offline key made before
            return answer
        self.state["failed"] = self.state.get("failed") or int(time.time())
        self.save()
        raise LicenseError("unreachable")

    def keep(self, action, answer):
        """Keeps what every signed answer carries: the product's offers and terms."""
        s = self.state
        s["heard"], s["failed"] = s.get("heard") or int(time.time()), 0
        if "offers" in answer and self.signed(action, answer, 2):
            s["offers"] = [o for o in str(answer["offers"]).split(",") if o]
            s["features"] = "licensed" if answer.get("features") == "licensed" else "full"
            s["buy_url"] = _https(answer.get("buy_url"))
        if isinstance(answer.get("terms"), str) and self.signed(action, answer, 3):
            ts, kept = int(answer["signature3"]["ts"]), s.get("terms") or {}
            terms = json.loads(answer["terms"])
            if ts >= kept.get("ts", 0):  # never an older answer, sent again
                s["terms"] = dict(terms, ts=ts)
                self.keep_move(terms.get("successor"), str(answer["signature3"]["kid"]))

    def keep_move(self, successor, kid):
        """Remembers a move to another server: its own answers won't repeat it."""
        now, url = time.time(), _https((successor or {}).get("url"))
        known = [m for m in self.state.get("moves", []) if m["at"] <= now]
        for m in known:
            if m["url"] == url:
                kid = m["old"]
        moves = [m for m in known if m["url"] != url]
        if url and int(successor.get("at") or 0) > 0:
            moves.append({"url": url, "at": int(successor["at"]), "keys": successor.get("keys") or {}, "old": kid})
        self.state["moves"] = moves[-5:]

    # ---------- What the user does ----------

    def activate(self, email, key, mode=""):
        """Turns the license on here. mode "move" frees the installations it is on first.
        Raises LicenseError with the store's refusal; a license already here then stays.
        An offline key goes in the same field; it has the email inside and needs no connection."""
        if key.strip().upper().startswith("CIELO1."):
            return self.activate_offline(key)
        email, key = email.strip().lower(), re.sub(r"[^A-Za-z0-9\-]", "", key)
        with self.lock:
            answer = self.call("activate", key, email, **({"mode": mode} if mode else {}))
            if answer["status"] != "valid":
                self.save()
                raise LicenseError(answer["status"], answer)
            old = self.license()
            self.state.update(email=email, key=key, site=self.install, claim=None, offline="")
            self.remember(answer)
            if old and old["key"] != key:
                try:
                    self.call("deactivate", old["key"], old["email"])  # one license at a time
                except LicenseError:
                    pass
            self.save()

    def activate_offline(self, text):
        """Turns an offline key on, without the store. check() confirms it online when it can."""
        with self.lock:
            status, data = self.read_offline(text)
            if status != "valid":
                raise LicenseError("offline_" + status, data)
            known, ts = self.state.get("answered") or ["", 0]
            if known == data["key"] and ts > data["issued"]:
                raise LicenseError("offline_replaced", data)  # the store has said something newer about this license
            self.state.update(offline="".join(text.split()), checked=0, retry=0)
            self.save()

    def deactivate(self):
        """Frees the license from this installation and forgets the key.
        Raises LicenseError("unreachable") when the store could not be told: the key is gone here all the same."""
        with self.lock:
            s, lic = self.state, self.license()
            try:
                if lic:
                    self.call("deactivate", lic["key"], lic["email"])
            finally:
                for field in ("offline", "key", "email", "site", "status", "expires", "plan", "includes", "notice", "claim"):
                    s.pop(field, None)
                s["checked"] = 0
                self.save()

    def uninstall(self):
        """For your uninstaller: frees the license, says the app is gone, deletes the state."""
        heard = self.state.get("heard")
        try:
            self.deactivate()
        except LicenseError:
            pass
        if heard and not self.closed():
            self.post(self.servers()[0] + "event", dict(self.body(), event="removed"), timeout=3)
        if os.path.exists(self.path):
            os.remove(self.path)

    # ---------- Get license and Buy, without typing a key ----------

    def claim(self, email, plan="free"):
        """Asks for a free license (the store emails a link to confirm) or a plan from
        screen()["plans"] (returns the checkout address to open in the browser). Then call poll_claim()."""
        with self.lock:
            for server in self.servers():
                answer = self.post(server + "claim", dict(self.body(), email=email, plan=plan))
                if answer:
                    break
            else:
                raise LicenseError("unreachable")
            if answer["status"] not in ("pending", "checkout"):
                raise LicenseError(answer["status"], answer)
            self.state["claim"] = {"claim": answer["claim"], "token": answer["token"], "server": server, "at": int(time.time())}
            self.save()
            return _https(answer.get("checkout_url"))

    def poll_claim(self):
        """Every 5 seconds or so while the license screen is open. True once the license is on."""
        claim = self.state.get("claim")
        if not claim:
            return self.is_active()
        answer = self.post(claim["server"] + "claim/status", {"claim": claim["claim"], "token": claim["token"]}) or {}
        if answer.get("status") == "ready":
            self.activate(answer["email"], answer["license_key"])  # signed, unlike the claim calls
            return True
        if answer.get("status") == "expired" or time.time() - claim["at"] > DAY:
            with self.lock:
                self.state["claim"] = None
                self.save()
        return False

    # ---------- The check, in the background ----------

    def remember(self, answer):
        s = self.state
        s.update(status=answer["status"], notice=str(answer.get("notice") or ""), checked=int(time.time()))
        if "expires" in answer:
            s["expires"] = str(answer["expires"])
        if answer["status"] == "valid":
            s["includes"] = [i for i in _text(answer.get("includes")).split(",") if i]
        if "new_version" in answer:
            s["new_version"] = str(answer["new_version"])

    def check(self, force=False):
        """Asks the store when it is time, or now. Returns the signed answer, or None. Call it from a
        background thread or job, never while the user waits."""
        with self.lock:
            s, now = self.state, time.time()
            wait = 7 * DAY if self.closed() else EVERY
            if not force and (now < s.get("checked", 0) + wait or now < s.get("retry", 0)):
                return None
            mine = self.license()
            try:
                if mine.get("offline"):  # online after all: the store's answer now counts, also a refusal
                    answer = self.call("activate", mine["key"], mine["email"])
                    s.update(key=mine["key"], email=mine["email"], site=self.install, offline="", expires="", includes=[])
                    self.remember(answer)
                    self.save()
                answer = self.call("update", *((mine["key"], mine["email"]) if mine else ()), **({"fresh": 1} if force else {}))
            except LicenseError:
                s["retry"] = int(now + HOUR + random.randint(0, 600))
                self.save()
                return None
            if mine:
                self.remember(answer)
            else:
                s.update(checked=int(now), new_version=str(answer.get("new_version") or ""))
            s["retry"] = 0
            self.save()
            return answer

    def start(self):
        """Checks in a daemon thread for as long as the app runs."""
        def run():
            time.sleep(random.randint(5, 60))  # not while the app starts, and not every copy at once
            while True:
                try:
                    self.check()
                except Exception:  # a full disk, say: licensing must never take the app down
                    pass
                time.sleep(600)
        threading.Thread(target=run, name="license", daemon=True).start()

    # ---------- Updates ----------

    def download(self, url, sha256, target=None, limit=64 << 20):
        """Fetches a file and checks its SHA-256. Returns its bytes, or the path when target is given."""
        if not _https(url) or not re.fullmatch(r"[0-9a-f]{64}", sha256 or ""):
            raise LicenseError("bad_release")
        digest, size, data = hashlib.sha256(), 0, []
        part = target + ".part" if target else None
        out = open(part, "wb") if target else None
        try:
            with urllib.request.urlopen(urllib.request.Request(url, headers={"User-Agent": self.agent}), timeout=30) as r:
                for block in iter(lambda: r.read(1 << 16), b""):
                    size += len(block)
                    if size > limit:
                        raise LicenseError("bad_release")
                    digest.update(block)
                    out.write(block) if out else data.append(block)
            if digest.hexdigest() != sha256:
                raise LicenseError("bad_checksum")
            if not out:
                return b"".join(data)
            out.close()
            os.replace(part, target)
            return target
        except OSError:
            raise LicenseError("unreachable")
        finally:
            if out:
                out.close()
                if os.path.exists(part):
                    os.remove(part)  # never leave an unchecked file behind

    def json_at(self, url):
        try:
            with urllib.request.urlopen(urllib.request.Request(url, headers={
                    "User-Agent": self.agent, "Accept": "application/json"}), timeout=15) as r:
                return json.loads(r.read(4 << 20))
        except (OSError, ValueError):
            raise LicenseError("unreachable")

    def release_file(self, answer):
        """The address of the release's first file, from the signed package. Release signatures
        ("#signed") are not in this example: it refuses instead of skipping the check."""
        where, _, flags = _text(answer.get("package")).partition("#")
        if "signed" in flags.split("#"):
            raise LicenseError("needs_release_signature")
        if where.startswith("github:"):
            for tag in ("v" + answer["new_version"], answer["new_version"]):
                try:
                    release = self.json_at("https://api.github.com/repos/%s/releases/tags/%s" % (where[7:], tag))
                    return release["assets"][0]["browser_download_url"]
                except (LicenseError, KeyError, IndexError):
                    continue
            raise LicenseError("unreachable")
        if where.startswith("url:https://"):
            latest = self.json_at(where[4:])
            if str(latest.get("version", "")).lstrip("v") != answer["new_version"]:
                raise LicenseError("unreachable")  # the store has not seen this release yet
            return latest.get("package") or latest.get("download_url")
        return where

    def download_update(self, platform, folder):
        """Downloads the new version's file for a platform, checked, and returns its path; None when there is
        nothing newer. The release's first file is release.json (docs/APPS.md, "Publish releases").
        Asks the store again first, so a license that has just ended downloads nothing."""
        answer = self.check(force=True)
        if not answer:
            raise LicenseError("unreachable")
        version = _text(answer.get("new_version"))
        if not version or not newer(version, self.version):
            return None
        if not answer.get("package"):
            raise LicenseError("no_updates", answer)  # this license doesn't include it
        manifest = json.loads(self.download(self.release_file(answer), answer.get("package_sha256"), limit=1 << 20))
        entry = manifest.get("files", {}).get(platform)
        if manifest.get("product") != self.product or manifest.get("version") != version or not entry:
            raise LicenseError("bad_release")
        name = os.path.basename(entry["url"].split("?")[0])
        if not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9._+\-]*", name):
            raise LicenseError("bad_release")
        return self.download(entry["url"], entry["sha256"], os.path.join(folder, name), limit=4 << 30)
