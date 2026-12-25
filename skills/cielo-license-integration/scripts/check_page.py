#!/usr/bin/env python3
"""Checks a repo's product-page.md before the store makes a page from it.

  python3 check_page.py path/to/repo

Names what the page would leave out or show wrong. Exits 1 when something is wrong.
Nothing to install.
"""
import os
import re
import sys
from urllib.parse import unquote

FIELDS = ("tagline", "icon", "website", "documentation", "demo", "support")
KINDS = {b"\x89PNG\r\n\x1a\n": "png", b"\xff\xd8\xff": "jpg", b"GIF8": "gif", b"RIFF": "webp"}
problems, notes = [], []


def picture(root, path, what):
    if re.match(r"[a-z]+:|//", path, re.I):
        problems.append(f"{what} is on another site; put the picture in the repo: {path}")
        return
    file = os.path.normpath(os.path.join(root, unquote(re.sub(r"[?#].*$", "", path)).lstrip("/")))
    if not os.path.realpath(file).startswith(os.path.realpath(root) + os.sep) or not os.path.isfile(file):
        problems.append(f"{what} is not in the repo: {path}")
        return
    with open(file, "rb") as handle:
        start = handle.read(12)
    if not any(start.startswith(mark) for mark in KINDS):
        problems.append(f"{what} is not a PNG, JPEG, GIF or WebP picture: {path}")
    if os.path.getsize(file) > 5 * 1024 * 1024:
        problems.append(f"{what} is larger than 5 MB: {path}")


def main():
    if len(sys.argv) != 2 or not os.path.isdir(sys.argv[1]):
        sys.exit(__doc__)
    root = sys.argv[1]
    file = os.path.join(root, "product-page.md")
    if not os.path.isfile(file):
        readme = os.path.isfile(os.path.join(root, "readme.txt"))
        sys.exit("FIX  no product-page.md in the top folder" + ("; the store would use readme.txt" if readme else ", and no readme.txt either"))
    if os.path.getsize(file) > 512 * 1024:
        problems.append("the file is larger than 512 KB")
    text = open(file, encoding="utf-8-sig", errors="replace").read().replace("\r\n", "\n")
    if "\ufffd" in text:
        problems.append("the file is not UTF-8")
    head = re.match(r"\s*---[ \t]*\n(.*?)\n---[ \t]*(?:\n|\Z)", text, re.S)
    fields = {}
    if head:
        text = text[head.end():]
        for line in head.group(1).split("\n"):
            pair = re.match(r"([A-Za-z_-]+):[ \t]*(.*)$", line)
            if pair:
                fields[pair.group(1).lower()] = pair.group(2).strip().strip("\"'")
            elif line.strip():
                problems.append(f"not understood between the --- lines (one \"name: value\" a line): {line.strip()}")
    if not fields.get("tagline"):
        problems.append("no tagline: start the file with ---, tagline: one sentence, ---")
    for name, value in fields.items():
        if name not in FIELDS:
            notes.append(f"\"{name}\" is not used; known: {', '.join(FIELDS)}")
        elif name not in ("tagline", "icon") and not re.match(r"(https?://|mailto:)\S+$", value):
            problems.append(f"{name} needs a full address: {value}")
    if fields.get("icon"):
        picture(root, fields["icon"], "the icon")

    text = re.sub(r"<!--.*?-->", "", text, flags=re.S)
    words = re.sub(r"```.*?(```|\Z)|`[^`\n]+`", "", text, flags=re.S)
    pictures = re.findall(r"!\[([^\]\n]*)\]\(\s*<?([^)\s>]+)", words)
    for caption, path in pictures:
        picture(root, path, "a picture")
        if not caption.strip():
            notes.append(f"a picture without words between [ and ], for people who can't see it: {path}")
    if len({path for _, path in pictures}) + bool(fields.get("icon")) > 30:
        problems.append("more than 30 pictures")
    for label, url in re.findall(r"(?<!!)\[([^\[\]\n]+)\]\(\s*<?([^)\s>]+)", words):
        if not re.match(r"https?://|mailto:", url):
            problems.append(f"the link \"{label}\" needs a full https:// address: {url}")
    for tag in sorted(set(re.findall(r"</?[a-z][a-z0-9]*(?:\s[^>\n]*)?/?>", words))):
        problems.append(f"HTML shows as text: {tag}")
    if re.search(r"[$€£]\s?\d|\b\d+\s?(USD|EUR|GBP)\b", words):
        notes.append("a price in the text: the store shows the real ones, so this can go out of date")
    titles = [t.strip().lower().rstrip(":.?!") for t in re.findall(r"^##[ \t]+(.+?)[ \t#]*$", words, re.M)]
    if not re.split(r"^##[ \t]", words, maxsplit=1, flags=re.M)[0].replace("#", "").strip():
        notes.append("no introduction before the first ## heading")
    if not {"features", "key features", "highlights"} & set(titles):
        notes.append("no \"## Features\" section")

    for line in problems:
        print("FIX ", line)
    for line in notes:
        print("NOTE", line)
    if not problems:
        print("OK   the store can make a page from it")
    sys.exit(1 if problems else 0)


if __name__ == "__main__":
    main()
