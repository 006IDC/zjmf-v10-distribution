"""Common checks for public V10 extensions. Run from the repository root."""
import re
import subprocess
from pathlib import Path

PROJECT = "distribution"
# The listing number is independent of the plugin version and review status.
MARKET_ID = None
LINK_REQUIRED = False
HOST = "my.idcsmart.com"
PATH = "/shop/shop_detail.html?id="


def verify_market(text, number, required):
    # Only a clickable Markdown destination with the exact public URL counts.
    # Do not grant the marketplace host a general exception in the source tree.
    target = "https://" + HOST + PATH + str(number)
    token = "](" + target + ")"
    count = text.count(token) if number else 0
    rest = text.replace(token, "]()", 1) if count else text
    if (required and not count) or count > 1 or HOST in rest.lower() or "shop_detail.html" in rest.lower():
        raise ValueError("Check the HTTPS marketplace link and this application's ID in README.md")
    if count and not re.search(r"(?m)(?<![!\\])\[[^\]\n]+\]\(" + re.escape(target) + r"\)", text):
        raise ValueError("Use a labeled market link in README.md")


def test_market():
    url = "https://" + HOST + PATH + "1234"
    link = "[market](" + url + ")"
    verify_market(link, 1234, True)
    verify_market("", None, False)
    for invalid in ("", link * 2, "!" + link, url, link.replace("1234", "4321"),
                    link.replace("https:", "http:"), link.replace(HOST, HOST + ".example.org"),
                    link.replace("1234", "1234&next=1"), link.replace("/shop/", "/other/")):
        try:
            verify_market(invalid, 1234, True)
        except ValueError:
            continue
        raise ValueError("Market link regression test failed")


def main():
    test_market()
    readme = Path("README.md").read_text(encoding="utf-8")
    verify_market(readme, MARKET_ID, LINK_REQUIRED)
    release = "https://github.com/006IDC/zjmf-v10-" + PROJECT + "/releases/download/"
    if not re.search(r"\]\(" + re.escape(release) + r"v[\w.-]+/[\w.-]+\.zip\)", readme):
        raise ValueError("Missing this repository's GitHub installer link")
    if not Path("LICENSE").is_file() or "10.7.5" not in readme:
        raise ValueError("Check the license and supported V10 version")
    tracked = subprocess.check_output(["git", "ls-files", "-z"]).decode().split("\0")
    count = 0
    for name in filter(None, tracked):
        path = Path(name)
        if path.is_symlink() or path.name.lower() in {".env", ".netrc", "v10-manifest.json"}:
            raise ValueError("Unexpected symlink, local settings or legacy manifest")
        if path.suffix.lower() == ".php":
            subprocess.run(["php", "-n", "-l", str(path.resolve())], check=True,
                           stdout=subprocess.DEVNULL)
            count += 1
    if count == 0:
        raise ValueError("No PHP sources found")
    print(f"V10 checks passed: {PROJECT}, {count} PHP files")


if __name__ == "__main__":
    main()
