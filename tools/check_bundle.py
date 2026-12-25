"""Verify a server archive against HEAD before extracting or publishing it."""

import hashlib
import posixpath
import re
import subprocess
import sys
import tarfile
from pathlib import Path
from urllib.parse import unquote, urlsplit


def require(ok, message):
    if not ok:
        raise SystemExit(message)


def headings(text):
    for title in re.findall(r"^#{1,6} (.+)$", text, re.M):
        title = re.sub(r"\[([^]]+)\]\([^)]*\)", r"\1", title)
        yield re.sub(r"[^\w -]", "", title.lower()).replace(" ", "-")


def check_links(files):
    for name, text in files.items():
        for link in re.findall(r"\]\(([^ )]+)\)", text):
            url = urlsplit(link)
            if url.scheme or url.netloc:
                continue
            target = Path(name)
            if url.path:
                target = target.parent / unquote(url.path)
            doc = files.get(posixpath.normpath(target))
            require(doc is not None, f"{name}: missing file in server archive: {link}")
            if url.fragment:
                require(unquote(url.fragment) in set(headings(doc)), f"{name}: missing heading: {link}")


def check(archive):
    tree = subprocess.check_output(["git", "ls-tree", "-rz", "HEAD"]).decode()
    files = {}
    for entry in tree.rstrip("\0").split("\0"):
        meta, name = entry.split("\t", 1)
        files[name] = meta.split()
    expected = set("""VERSION LICENSE CHANGELOG.md .dockerignore Dockerfile compose.yaml composer.json composer.lock
        package.json package-lock.json tsconfig.json vite.config.ts bin/drengi bin/console bin/keys.php bin/server
        docs/13-server.md docs/14-api.md docs/15-mcp.md docs/16-receipts.md contracts/openapi.json
        docker/web.conf public/index.php""".split())
    expected.update(name for name in files if name.startswith(("frontend/", "src/", "migrations/")))
    docs = {}
    with tarfile.open(archive, "r:gz") as bundle:
        for item in bundle:
            name = item.name
            require(name in expected and name in files, f"Unexpected or duplicate archive entry: {name}")
            expected.remove(name)
            mode, kind, oid = files[name]
            require(item.isfile() and kind == "blob" and mode in ("100644", "100755")
                    and item.mode == int(mode[-3:], 8), f"Invalid file or mode: {name}")
            require(not (item.uid or item.gid or item.uname or item.gname or item.pax_headers),
                    f"Unexpected archive metadata: {name}")
            data = bundle.extractfile(item).read()
            digest = hashlib.new("sha1" if len(oid) == 40 else "sha256", f"blob {len(data)}\0".encode())
            digest.update(data)
            require(digest.hexdigest() == oid, f"Archive differs from HEAD: {name}")
            docs[name] = data.decode() if name.endswith(".md") else ""
        require(not expected, f"Missing archive entries: {sorted(expected)}")
        check_links(docs)
        print(f"OK {len(bundle.getmembers())} archive entries, Git contents, modes, metadata and local links")


if __name__ == "__main__":
    check(sys.argv[1])
