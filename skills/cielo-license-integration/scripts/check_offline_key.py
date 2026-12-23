#!/usr/bin/env python3
"""Check an offline key from a Cielo License Server: a license an app checks by itself.

Library use:
    from check_offline_key import check
    status, license = check(text, "acme-studio", my_computer_id, {"3f9a0c1d2e4b5a69": "<base64 key>"})

    valid           use license["plan"], license["includes"], license["expires"]
    expired         the license has ended (license["expires"]): as an expired license online
    ended           this offline key's own last day is over: ask for a new one, or go online
    wrong_computer  made for another computer ID
    wrong_product   made for another product
    clock           this computer's clock is more than a day before the key was made
    invalid         not an offline key, changed, cut short, or signed by an unknown key

CLI use:
    python3 check_offline_key.py acme.license acme-studio <computer id> keys.json
    (keys.json: {"<kid>": "<base64 public key>"}; exit 0 = valid, 1 = anything else)

Needs the "cryptography" package (pip install cryptography).
"""
import base64
import datetime
import json
import sys
import time

from cryptography.exceptions import InvalidSignature
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PublicKey

PREFIX = "CIELO1"
CONTEXT = b"cls-key-v1\n"


def _decode(part):
    return base64.b64decode(part + "=" * (-len(part) % 4), altchars=b"-_", validate=True)


def read(text, public_keys):
    """The key's contents when a built-in public key signed it, else None."""
    parts = "".join(str(text).split()).split(".")  # Emails and copying may have wrapped the line.
    if len(parts) != 3 or parts[0] != PREFIX:
        return None
    try:
        data = json.loads(_decode(parts[1]))
        public = base64.b64decode(public_keys[data["kid"]])
        Ed25519PublicKey.from_public_bytes(public).verify(_decode(parts[2]), CONTEXT + parts[1].encode("ascii"))
    except (InvalidSignature, KeyError, TypeError, ValueError):
        return None
    return data if data.get("v") == 1 else None


def check(text, product, computer_id, public_keys, now=None):
    now = time.time() if now is None else now
    data = read(text, public_keys)
    if data is None:
        return "invalid", None
    today = datetime.datetime.fromtimestamp(now, datetime.timezone.utc).strftime("%Y-%m-%d")
    if data["product"] not in (product, "all-access"):
        return "wrong_product", data
    if data["site"] and data["site"] != computer_id.strip().lower():
        return "wrong_computer", data
    if now < data["issued"] - 86400:
        return "clock", data
    if data["until"] and today > data["until"]:  # Dates count through that day, UTC.
        return "ended", data
    if data["expires"] != "lifetime" and today > data["expires"]:
        return "expired", data
    return "valid", data


def main(argv):
    if len(argv) != 5:
        print(__doc__)
        return 2
    with open(argv[1], encoding="utf-8") as f, open(argv[4], encoding="utf-8") as k:
        status, data = check(f.read(), argv[2], argv[3], json.load(k))
    print(status)
    if data:
        print(json.dumps(data, indent=2))
    return 0 if status == "valid" else 1


if __name__ == "__main__":
    sys.exit(main(sys.argv))
