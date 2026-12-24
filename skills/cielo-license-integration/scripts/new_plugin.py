#!/usr/bin/env python3
"""Makes a new WordPress plugin with licensing from assets/starter-plugin/.

  python3 new_plugin.py --slug recipe-box --name "Recipe Box" --store https://shop.example.com \\
      --out ./recipe-box [--author "Your name"] [--sdk cielo-license-sdk.zip] [--config cielo-license.json]

--sdk and --config are the two downloads from the store's Licenses > Integrate page; add
them later if the product isn't on the store yet. Python 3.8 or later, nothing to install.
"""
import argparse
import json
import re
import shutil
import sys
import zipfile
from pathlib import Path

STARTER = Path(__file__).resolve().parent.parent / "assets" / "starter-plugin"


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--slug", required=True, help="Product ID and folder name: lower case, digits, -")
    ap.add_argument("--name", required=True)
    ap.add_argument("--store", required=True, help="the store's address, https://…")
    ap.add_argument("--out", required=True, help="a new folder; its name should be the slug")
    ap.add_argument("--author", default="")
    ap.add_argument("--sdk", help="cielo-license-sdk.zip")
    ap.add_argument("--config", help="cielo-license.json for this product")
    a = ap.parse_args()

    if not re.fullmatch(r"[a-z][a-z0-9]*(-[a-z0-9]+)*", a.slug) or a.slug == "all-access":
        sys.exit("The slug must be lower case letters, digits and single dashes, and start with a letter.")
    if not re.fullmatch(r"https://[^\s/]+(/\S*)?", a.store):
        sys.exit("The store's address must start with https://")
    if re.search(r"[\r\n*/\\'\"<>$`]", a.name + a.author):
        sys.exit("The name and author can't hold quotes, slashes, * < > $ or `.")
    out = Path(a.out)
    if out.exists() and any(out.iterdir()):
        sys.exit(f"{out} is not empty; nothing was written.")
    if a.config:
        config = json.loads(Path(a.config).read_text(encoding="utf-8"))
        if config.get("slug") != a.slug:
            sys.exit(f"{a.config} is for \"{config.get('slug')}\", not \"{a.slug}\".")

    under = a.slug.replace("-", "_")
    if len(under) + len("_item") > 20:  # WordPress's limit for a post type's name.
        post_type = under[:15].rstrip("_") + "_item"
    else:
        post_type = under + "_item"
    words = (
        ("acme_widgets_item", post_type),
        ("https://shop.example.com", a.store.rstrip("/")),
        ("ACME_WIDGETS", under.upper()),
        ("Acme_Widgets", "_".join(w.capitalize() for w in a.slug.split("-"))),
        ("acme_widgets", under),
        ("acme-widgets", a.slug),
        ("Acme Widgets", a.name),
        ("Contributors: acme", "Contributors: " + (re.sub(r"[^a-z0-9]", "", a.author.lower()) or a.slug.replace("-", ""))),
        ("Author:            Acme", "Author:            " + (a.author or a.name)),
    )
    for src in sorted(STARTER.rglob("*")):
        if src.is_dir():
            continue
        rel = str(src.relative_to(STARTER)).replace("acme-widgets", a.slug)
        text = src.read_text(encoding="utf-8")
        for old, new in words:
            text = text.replace(old, new)
        dest = out / rel
        dest.parent.mkdir(parents=True, exist_ok=True)
        dest.write_text(text, encoding="utf-8", newline="\n")
        shutil.copymode(src, dest)

    left = []
    if a.sdk:
        with zipfile.ZipFile(a.sdk) as z:
            names = [n for n in z.namelist() if re.fullmatch(r"cielo-license/[\w.-]+", n)]
            if "cielo-license/cielo-license.php" not in names:
                sys.exit(f"{a.sdk} is not the SDK from Licenses > Integrate.")
            for n in names:
                (out / "cielo-license").mkdir(exist_ok=True)
                (out / n).write_bytes(z.read(n))
    else:
        left.append("Unzip the SDK from Licenses > Integrate here (it makes cielo-license/). The plugin can't start without it.")
    if a.config:
        shutil.copyfile(a.config, out / "cielo-license.json")
    else:
        left.append("Put the product on the store, then replace cielo-license.json with the one from Licenses > Integrate.")
    left.append("Paste the External services text from Licenses > Integrate into readme.txt.")
    left.append("Replace the sample widgets and CSV export with the plugin's own work.")

    print(f"Made {out}")
    print("Still to do:")
    for line in left:
        print(" -", line)


if __name__ == "__main__":
    main()
