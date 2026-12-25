"""Prepare local release assets. No remote access, tag creation or publication."""

import hashlib
import os
import subprocess
import tempfile
from pathlib import Path

from check_bundle import check, require


def git(*args):
    return subprocess.check_output(["git", *args], text=True).strip()


def main():
    require(not git("status", "--porcelain"), "Commit changes or use a clean checkout")
    require(not git("ls-files", "-ci", "--exclude-standard"), "Ignored files are tracked")
    sha = git("rev-parse", "HEAD")
    directory = Path.cwd() / "var" / "releases" / sha
    directory.parent.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(dir=directory.parent) as temp:
        work = Path(temp)
        # A private directory around a normal checkout preserves executable and read bits.
        os.umask(0o022)
        subprocess.run(["git", "clone", "-q", "--no-local", "-n", ".", str(work / "app")], check=True)
        os.chdir(work / "app")
        git("checkout", "-q", "--detach", sha)
        subprocess.run(["composer", "--no-plugins", "validate", "--strict"], check=True)
        version = subprocess.check_output(["bin/drengi", "version"], text=True).strip()
        output = directory if directory.exists() else work / "assets"
        archive = output / f"drengi-server-{version}.tar.gz"
        sums = output / "SHA256SUMS"
        if output != directory:
            output.mkdir()
            built = subprocess.check_output(["bin/drengi", "bundle"], text=True).strip()
            Path(built).rename(archive)
        check(archive)
        line = f"{hashlib.sha256(archive.read_bytes()).hexdigest()}  {archive.name}\n"
        if output == directory:
            require(sums.read_bytes() == line.encode(), "Cached SHA256SUMS mismatch")
        else:
            sums.write_text(line, encoding="ascii")
            output.rename(directory)
        os.chdir(directory.parent)
    print(directory)


if __name__ == "__main__":
    main()
