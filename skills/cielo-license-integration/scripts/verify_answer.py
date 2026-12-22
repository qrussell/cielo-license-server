#!/usr/bin/env python3
"""Check a Cielo License Server answer's signature (v1 "signature", v2 "signature2" or v3 "signature3").

Library use:
    from verify_answer import verify
    ok = verify(answer, "update", "acme-widgets", "example.com", {"3f9a0c1d2e4b5a69": "<base64 key>"})

CLI use:
    python3 verify_answer.py answer.json update acme-widgets example.com keys.json [--v2|--v3] [--max-skew 86400]
    (keys.json: {"<kid>": "<base64 public key>"}; exit 0 = valid, 1 = refused)

Needs the "cryptography" package (pip install cryptography).
"""
import base64
import binascii
import json
import sys
import time

from cryptography.exceptions import InvalidSignature
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PublicKey

FIELDS_V1 = ["status", "expires", "updates_end", "new_version", "package", "package_sha256", "includes"]
FIELDS_V2 = FIELDS_V1 + ["offers", "unlicensed", "buy_url", "features"]
FIELDS_V3 = FIELDS_V2 + ["terms"]  # terms is a JSON text: verify it first, then json.loads() it
FIELDS = {1: FIELDS_V1, 2: FIELDS_V2, 3: FIELDS_V3}
MAX_SKEW = 86400


def normalise_domain(host):
    """Host as the server stores it: lower case, no leading 'www.', port kept."""
    host = host.strip().lower()
    if "://" in host:
        host = host.split("://", 1)[1]
    host = host.split("/", 1)[0]
    if host.startswith("www."):
        host = host[4:]
    return host


def _text(value):
    if value is None or isinstance(value, (dict, list)):
        return ""
    if isinstance(value, bool):
        return "1" if value else ""  # PHP's (string) cast
    return str(value)


def signed_text(answer, action, product, site, ts, version=1):
    lines = ["cls-sig-v%d" % version, action, site, product]
    for field in FIELDS[version]:
        lines.append(_text(answer.get(field)))
    lines.append(str(ts))
    return "\n".join(lines).encode("utf-8")


def verify(answer, action, product, my_domain, public_keys, version=1, now=None, max_skew=MAX_SKEW):
    """True only if the answer is signed by a built-in key, for this site and product, and recent."""
    if not isinstance(answer, dict):
        return False
    sig = answer.get("signature" if version == 1 else "signature%d" % version)
    if not isinstance(sig, dict):
        return False
    kid = str(sig.get("kid", ""))
    key_b64 = public_keys.get(kid)
    if not kid or not key_b64 or not sig.get("sig"):
        return False
    site = str(sig.get("site", ""))
    try:
        ts = int(sig.get("ts", 0))
    except (TypeError, ValueError):
        return False
    if site != normalise_domain(my_domain):
        return False
    if abs((time.time() if now is None else now) - ts) > max_skew:
        return False
    try:
        signature = base64.b64decode(sig["sig"], validate=True)
        public = base64.b64decode(key_b64, validate=True)
    except (binascii.Error, ValueError, TypeError):
        return False
    if len(signature) != 64 or len(public) != 32:
        return False
    try:
        Ed25519PublicKey.from_public_bytes(public).verify(
            signature, signed_text(answer, action, product, site, ts, version)
        )
        return True
    except InvalidSignature:
        return False


def key_id(public_key_b64):
    """First 16 hex characters of SHA-256 of the raw public key."""
    import hashlib

    return hashlib.sha256(base64.b64decode(public_key_b64)).hexdigest()[:16]


def main(argv):
    if len(argv) < 6:
        print(__doc__)
        return 2
    answer = json.load(open(argv[1]))
    keys = json.load(open(argv[5]))
    version = 3 if "--v3" in argv else 2 if "--v2" in argv else 1
    skew = MAX_SKEW
    if "--max-skew" in argv:
        skew = int(argv[argv.index("--max-skew") + 1])
    ok = verify(answer, argv[2], argv[3], argv[4], keys, version=version, max_skew=skew)
    print("valid" if ok else "refused")
    return 0 if ok else 1


if __name__ == "__main__":
    sys.exit(main(sys.argv))
