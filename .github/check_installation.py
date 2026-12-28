"""Validate first-install instructions and package links offline."""
import json
from pathlib import Path
root = Path(__file__).resolve().parents[1]
meta = json.loads((root / "docs/RELEASE-ASSETS.json").read_text())
tag = meta["version"]
release_tag = meta.get("release_tag", tag)
if release_tag not in (tag, tag + "-r2", tag + "-r3", tag + "-r4"):
    raise SystemExit("Unexpected release revision")
base = "https://github.com/006IDC/zjmf-v10-distribution/releases/download/" + release_tag + "/"
for name in ["README.md", "docs/INSTALLATION.md", f"docs/RELEASE-{release_tag[1:]}.md", f"docs/RELEASE-{release_tag[1:]}.md"]:
    text = (root / name).read_text()
    required = [base + meta["installer"], "10.7.5", "全新安装", "请勿直接覆盖"]
    if name != "README.md":
        required.extend([base + meta["checksum_file"], meta["extract_to"], meta["install_directory"] + "/"])
    for value in required:
        if value not in text:
            raise SystemExit(f"{name} missing {value}")
    if "v10-offline-upgrade-public" in text:
        raise SystemExit("Unexpected legacy upgrade link")
if "其他应用升级" not in (root / "docs/INSTALLATION.md").read_text():
    raise SystemExit("Missing native upgrade instructions")
print("PASS installation instructions", tag)
