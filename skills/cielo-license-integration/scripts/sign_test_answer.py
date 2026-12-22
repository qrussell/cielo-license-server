#!/usr/bin/env python3
"""Test helper: make a throwaway Ed25519 key and sign answers exactly like a
Cielo License Server does, for a pretend server in your tests.

    python3 sign_test_answer.py keygen > test-key.json
    python3 sign_test_answer.py sign test-key.json <action> <site> <product> '<answer json>' [ts]

`sign` prints the answer with "signature" (v1), "signature2" (v2) and "signature3" (v3) added.
"terms" may be given as an object; it is sent and signed as JSON text, like the server's.
Never use a test key in a release build, and never put a real store's secret key in tests.
Needs the "cryptography" package.
"""
import base64
import hashlib
import json
import sys
import time

from cryptography.hazmat.primitives import serialization
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey

FIELDS = ["status", "expires", "updates_end", "new_version", "package", "package_sha256", "includes"]
FIELDS_V2 = FIELDS + ["offers", "unlicensed", "buy_url", "features"]
FIELDS_V3 = FIELDS_V2 + ["terms"]


def b64(data):
    return base64.b64encode(data).decode()


def keygen():
    private = Ed25519PrivateKey.generate()
    seed = private.private_bytes(serialization.Encoding.Raw, serialization.PrivateFormat.Raw, serialization.NoEncryption())
    public = private.public_key().public_bytes(serialization.Encoding.Raw, serialization.PublicFormat.Raw)
    return {
        "kid": hashlib.sha256(public).hexdigest()[:16],
        "public_key": b64(public),
        # 64-byte libsodium-style secret (seed + public), as the server stores it.
        "secret_key": b64(seed + public),
    }


def _text(value):
    if value is None or isinstance(value, (dict, list)):
        return ""
    if isinstance(value, bool):
        return "1" if value else ""
    return str(value)


def sign(key, answer, action, site, product, ts=None):
    ts = int(time.time()) if ts is None else int(ts)
    private = Ed25519PrivateKey.from_private_bytes(base64.b64decode(key["secret_key"])[:32])
    if isinstance(answer.get("terms"), dict):
        answer = dict(answer, terms=json.dumps(answer["terms"], separators=(",", ":")))
    out = dict(answer)
    for version, name, fields in ((1, "signature", FIELDS), (2, "signature2", FIELDS_V2), (3, "signature3", FIELDS_V3)):
        lines = ["cls-sig-v%d" % version, action, site, product]
        lines += [_text(answer.get(f)) for f in fields]
        lines.append(str(ts))
        sig = private.sign("\n".join(lines).encode("utf-8"))
        out[name] = {"v": version, "alg": "ed25519", "kid": key["kid"], "site": site, "ts": ts, "sig": b64(sig)}
    return out


def main(argv):
    if len(argv) >= 2 and argv[1] == "keygen":
        print(json.dumps(keygen(), indent=2))
        return 0
    if len(argv) >= 7 and argv[1] == "sign":
        key = json.load(open(argv[2]))
        ts = argv[7] if len(argv) > 7 else None
        print(json.dumps(sign(key, json.loads(argv[6]), argv[3], argv[4], argv[5], ts), indent=2))
        return 0
    print(__doc__)
    return 2


if __name__ == "__main__":
    sys.exit(main(sys.argv))
