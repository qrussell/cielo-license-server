#!/usr/bin/env python3
"""Checks a cielo-license.json before the store or a plugin reads it.

  python3 check_config.py path/to/cielo-license.json [--store]

The store silently replaces a value it doesn't know with its default; this names it
instead. --store: a file only for "Set up a product from GitHub", before the store has
filled in the "client" part. Exits 1 when something is wrong. Nothing to install.
"""
import base64
import hashlib
import json
import re
import sys
from datetime import date
from urllib.parse import urlparse

CHOICES = {
    "updates_from": ("github", "url", "server"),
    "unlicensed": ("update", "notify", "nothing"),
    "betas": ("beta_sites", "everyone", "off"),
    "features": ("full", "licensed"),
    "ended": ("same", "full", "stop"),
    "signed": ("off", "require"),
    "multisite": ("network", "site"),
}
TEXT = ("slug", "name", "repo", "free_from", "free_until", "free_expires", "paid_expires", "buy_url", "price",
        "updates_url", "addon_of", "usage_terms")
NUMBERS = ("sites", "woo_product_id", "trial_days", "grace_days")
PLAN = ("name", "term", "sites", "includes", "woo_product_id", "price")
CLIENT = ("servers", "public_keys", "get_url", "free_button", "buy_button", "buy_plan", "license_page", "local_mode",
          "premium_features", "premium_off", "closed_off", "release_keys", "option")
INCLUDES = ("updates", "templates", "addons", "support")
SLUG = r"[a-z0-9]+([-_][a-z0-9]+)*"
KEY = r"[a-z0-9]+(-[a-z0-9]+)*"
TERM = r"\+\d+ (day|week|month|year)s?"

problems, notes = [], []


def bad(text):
    problems.append(text)


def is_date(value):
    try:
        return bool(re.fullmatch(r"\d{4}-\d{2}-\d{2}", value)) and bool(date.fromisoformat(value))
    except ValueError:
        return False


def number(value):
    return isinstance(value, int) and not isinstance(value, bool) and value >= 0


def price(value, where):
    if value not in ("", None) and not re.fullmatch(r"\d+(\.\d{1,2})?", str(value)):
        bad(f'{where}: "{value}" is not a price. Write the number only, such as "49" or "9.99".')


def term(value, where):
    if value and not (isinstance(value, str) and (is_date(value) or re.fullmatch(TERM, value))):
        bad(f'{where}: "{value}" is neither a date (2030-12-31) nor a length (+1 year). Empty means lifetime.')


def keys(value, where):
    if not isinstance(value, list):
        return bad(f"{where} must be a list, such as [\"export-pdf\"].")
    for key in value:
        if not isinstance(key, str) or not re.fullmatch(KEY, key):
            bad(f'{where}: "{key}" must be lower case letters, digits and single dashes.')


def check(data, store_only):
    for field in data:
        if field not in CHOICES and field not in TEXT + NUMBERS + ("free_features", "plans", "client", "max_domains"):
            bad(f'"{field}" is not a field the store knows.')
    slug = data.get("slug")
    if not isinstance(slug, str) or not re.fullmatch(SLUG, slug) or slug == "all-access":
        bad("slug is needed: lower case letters, digits and -, the plugin's folder name.")
    for field, allowed in CHOICES.items():
        if field in data and data[field] not in allowed:
            bad(f'{field}: "{data[field]}" is not one of {", ".join(allowed)}. The store would use {allowed[0]}.')
    for field in TEXT:
        if field in data and not isinstance(data[field], (str, int, float)):
            bad(f"{field} must be text.")
    for field in NUMBERS:
        if field in data and not number(data[field]):
            bad(f"{field} must be a whole number, 0 or more.")
    for field in ("trial_days", "grace_days"):
        if number(data.get(field)) and data[field] > 365:
            bad(f"{field}: 365 is the most.")
    for field in ("free_from", "free_until"):
        if data.get(field) and not is_date(str(data[field])):
            bad(f"{field} must be a date such as 2030-01-01, or empty.")
    if data.get("free_until") and not data.get("free_from"):
        notes.append("free_until has no effect without free_from: no free licenses are given.")
    if data.get("free_from") and data.get("free_until") and str(data["free_until"]) < str(data["free_from"]):
        bad("free_until is before free_from.")
    term(data.get("free_expires"), "free_expires")
    term(data.get("paid_expires"), "paid_expires")
    price(data.get("price"), "price")
    if data.get("repo") and not re.fullmatch(r"[\w.-]+/[\w.-]+", str(data["repo"])):
        bad("repo must be owner/name, not a link.")
    for field in ("buy_url", "updates_url"):
        if data.get(field) and not str(data[field]).startswith("https://"):
            bad(f"{field} must start with https://")
    if data.get("updates_from") == "url" and not data.get("updates_url"):
        bad('updates_from "url" needs updates_url, the address of latest.json.')
    if data.get("addon_of") and data.get("addon_of") == slug:
        bad("addon_of names the plugin itself; it must name the free plugin it adds to.")
    if len(str(data.get("usage_terms", ""))) > 1000:
        bad("usage_terms: 1000 characters are the most.")
    keys(data.get("free_features", []), "free_features")

    plans = data.get("plans", {})
    if not isinstance(plans, dict):
        bad('plans must be an object: { "yearly": { … } }.')
        plans = {}
    for name, plan in plans.items():
        where = f"plans.{name}"
        if not re.fullmatch(SLUG, name) or not isinstance(plan, dict):
            bad(f"{where}: the plan's slug must be lower case letters, digits and -, and the plan an object.")
            continue
        for field in plan:
            if field not in PLAN + ("max_domains",):
                bad(f'{where}: "{field}" is not a field the store knows.')
        if not number(plan.get("sites", 1)):
            bad(f"{where}.sites must be a whole number; 0 is no limit.")
        term(plan.get("term"), f"{where}.term")
        price(plan.get("price"), f"{where}.price")
        includes = plan.get("includes", ["updates"])
        if not isinstance(includes, list) or not includes:
            bad(f"{where}.includes must be a list of what the license brings.")
        else:
            for item in includes:
                if item not in INCLUDES:
                    notes.append(f'{where}.includes: "{item}" works only if the store adds it with the cls_include_types filter.')

    client = data.get("client", {})
    if not isinstance(client, dict):
        bad("client must be an object.")
        client = {}
    for field in client:
        if field not in CLIENT:
            bad(f'client: "{field}" is not a field the SDK knows.')
    if client.get("local_mode", "full") not in ("full", "free"):
        bad("client.local_mode must be full or free.")
    premium = client.get("premium_features", [])
    keys(premium, "client.premium_features")
    if premium and not client.get("premium_off"):
        bad('client.premium_off is needed with premium features: one sentence on what "off" means.')
    if data.get("features") == "licensed" and not premium and not client.get("closed_off"):
        bad('features is "licensed", but client.premium_features is empty: nothing would need a license.')
    for key in data.get("free_features", []) if isinstance(data.get("free_features", []), list) else []:
        if isinstance(premium, list) and key not in premium:
            bad(f'free_features: "{key}" is not in client.premium_features.')
    if number(data.get("trial_days")) and data["trial_days"] and data.get("features") != "licensed":
        bad('trial_days has no effect unless features is "licensed".')
    if data.get("ended") == "stop" and not client.get("closed_off"):
        bad('ended "stop" works only for a plugin made for it, with client.closed_off and cielo_license_stopped().')
    if data.get("features") == "licensed" and not data.get("buy_url") and not data.get("price") \
            and not any(isinstance(p, dict) and (p.get("price") or p.get("woo_product_id")) for p in plans.values()) \
            and not data.get("woo_product_id"):
        notes.append("Features need a license, but nothing is on sale: add a plan with a price, or a buy_url.")

    if store_only:
        return
    servers = client.get("servers")
    if not isinstance(servers, list) or not servers:
        bad("client.servers is missing. Save the product on the store, then download the file from Licenses > Integrate.")
    else:
        for server in servers:
            parts = urlparse(str(server))
            if parts.scheme != "https" or not str(server).endswith("/wp-json/cielo-licenses/v1/"):
                notes.append(f"client.servers: {server} doesn't look like a License API address (https://…/wp-json/cielo-licenses/v1/).")
        if len(servers) < 2:
            notes.append("client.servers has no fallback address.")
    public = client.get("public_keys")
    if not isinstance(public, dict) or not public:
        bad("client.public_keys is missing.")
    else:
        for kid, key in public.items():
            try:
                raw = base64.b64decode(str(key), validate=True)
            except ValueError:
                raw = b""
            if len(raw) != 32 or hashlib.sha256(raw).hexdigest()[:16] != kid:
                bad(f"client.public_keys: the key under {kid} is not the one with that id.")


def main():
    args = [a for a in sys.argv[1:] if a != "--store"]
    if len(args) != 1 or args[0].startswith("-"):
        sys.exit(__doc__)
    text = open(args[0], encoding="utf-8").read()
    if len(text.encode()) > 65536:
        bad("The file is over 64 KB; the store refuses it.")
    if re.search(r"CIELO-[A-Z0-9]{20}|CLS_SIGNING_SECRET|\"(license_key|secret|secret_key|updates_end)\"", text, re.I):
        bad("It holds a license key, a secret or a Support ends date. Every customer can read this file: take it out.")
    try:
        data = json.loads(text)
    except ValueError as error:
        sys.exit(f"Not valid JSON: {error}")
    if not isinstance(data, dict):
        sys.exit("The file must hold one JSON object.")
    check(data, "--store" in sys.argv)
    for line in problems:
        print("FIX ", line)
    for line in notes:
        print("NOTE", line)
    if not problems:
        print("OK  ", data["slug"])
    sys.exit(1 if problems else 0)


if __name__ == "__main__":
    main()
