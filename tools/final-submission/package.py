"""Build the curated BarangGabay hand-in archive without exporting live data.

Run from the project root: python tools/final-submission/package.py
Use --dry-run to review the selected files without writing an archive.
The archive includes installed Composer dependencies unless --without-vendor is used.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import re
import subprocess
from pathlib import Path
from zipfile import ZIP_DEFLATED, ZipFile


ROOT = Path(__file__).resolve().parents[2]
ROOT_FILES = {
    ".env.example", ".gitignore", ".gitattributes", ".htaccess", ".dockerignore",
    "README.md", "composer.json", "composer.lock", "phpunit.xml.dist", "phpunit.database.xml.dist",
    "index.php", "Dockerfile", "docker-entrypoint.sh", "render.yaml",
}
SOURCE_DIRS = {"app", "config", "data", "lang", "routes", "tests", "bin", "docker", ".github"}
TOOLS = {
    "backup.php", "backup-task.bat", "hazard-check.php", "retry-translations.php",
    "check-translations.php", "backfill-translations.php", "strip_bom.php",
    "seed_manobo_pdf_dataset.php", "seed_comprehensive_demo.php", "seed_current_content.php",
    "seed-sample-content.php", "import-dictionaries-to-db.php", "import-bisaya-wiktionary.php",
    "import-bisaya-numbers.php", "build-manobo-json.php", "generate-manobo-ui.php",
    "rebuild-voice-index.php", "remove-demo-accounts.php",
}
DOC_SUFFIXES = {".md", ".txt", ".pdf", ".png", ".jpg", ".jpeg", ".json"}
TOOL_SUFFIXES = {".php", ".py", ".ps1", ".js", ".mjs", ".json", ".md"}
FORBIDDEN_PARTS = {".git", "scratch", "__pycache__", "node_modules", ".pytest_cache"}
SECRET_PATTERNS = (
    re.compile(rb"sk-ant-api\d+-[A-Za-z0-9_-]{35,}"),
    re.compile(rb"\bgh[pousr]_[A-Za-z0-9]{36,}\b"),
    re.compile(rb"-----BEGIN (?:RSA |EC |OPENSSH )?PRIVATE KEY-----"),
)


def allowed_source(rel: Path) -> bool:
    """Allowlist committed source; never automatically include new private files."""
    parts = rel.parts
    if not parts or any(part in FORBIDDEN_PARTS for part in parts):
        return False
    if rel.name.startswith(".env") and rel.as_posix() != ".env.example":
        return False
    if len(parts) == 1:
        return rel.name in ROOT_FILES
    if parts[0] in SOURCE_DIRS:
        return True
    if parts[0] == "public":
        return parts[1] != "uploads" and "payments" not in parts
    if parts[0] == "database":
        return parts[1] == "migrations" or rel.name in {"schema.sql", "schema.pgsql.sql"}
    if parts[0] == "storage":
        return rel.as_posix() == "storage/backups/README.md"
    if parts[0] == "tools":
        return parts[1] in {"sample-content", "current-content"} or rel.name in TOOLS
    return False


def selection(include_vendor: bool) -> list[Path]:
    # Git supplies the public source inventory. Worktree bytes include reviewed fixes.
    git = subprocess.run(
        ["git", "ls-files", "-z"], cwd=ROOT, check=True, capture_output=True
    ).stdout.decode("utf-8").split("\0")
    selected = {ROOT / name for name in git if name and allowed_source(Path(name))}
    new_files = subprocess.run(
        ["git", "ls-files", "--others", "--exclude-standard", "-z"],
        cwd=ROOT, check=True, capture_output=True,
    ).stdout.decode("utf-8").split("\0")
    # Include new implementation/test fixes, but never discover untracked data
    # or assets: those can be private even when placed alongside source files.
    for name in new_files:
        if not name:
            continue
        rel = Path(name)
        if allowed_source(rel) and (len(rel.parts) == 1 or rel.parts[0] in {"app", "config", "routes", "tests", "database"}):
            selected.add(ROOT / rel)
    for directory, extensions in (("docs/final-submission", DOC_SUFFIXES), ("tools/final-submission", TOOL_SUFFIXES)):
        folder = ROOT / directory
        if folder.is_dir():
            for path in folder.rglob("*"):
                if path.is_file() and path.suffix.lower() in extensions and not any(p in FORBIDDEN_PARTS for p in path.parts):
                    selected.add(path)
    if include_vendor:
        if not (ROOT / "vendor/autoload.php").is_file():
            raise SystemExit("vendor/autoload.php is missing. Run composer install or use --without-vendor.")
        selected.update(path for path in (ROOT / "vendor").rglob("*") if path.is_file())
    files = sorted(selected, key=lambda p: p.relative_to(ROOT).as_posix())
    for path in files:
        if not path.is_file() or path.is_symlink() or not path.resolve().is_relative_to(ROOT):
            raise SystemExit(f"Unsafe or missing input: {path.relative_to(ROOT)}")
    return files


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--output", type=Path, default=ROOT / "artifacts/final-submission/BarangGabay_Final_Project.zip")
    parser.add_argument("--without-vendor", action="store_true")
    parser.add_argument("--dry-run", action="store_true")
    args = parser.parse_args()
    output = args.output.resolve()
    if not output.is_relative_to(ROOT / "artifacts/final-submission") or output.suffix.lower() != ".zip":
        raise SystemExit("Output must be a ZIP under artifacts/final-submission/.")
    files = selection(not args.without_vendor)
    entries = []
    for path in files:
        content = path.read_bytes()
        # Dependency documentation includes public example PEM keys. Scan project
        # sources, while copying vendor packages unchanged from Composer's lock.
        if path.relative_to(ROOT).parts[0] != "vendor" and path.suffix.lower() in {".php", ".json", ".js", ".mjs", ".py", ".yml", ".yaml", ".md", ".txt", ".example"}:
            if any(pattern.search(content) for pattern in SECRET_PATTERNS):
                raise SystemExit(f"Possible private credential detected; review {path.relative_to(ROOT)} before packaging.")
        entries.append({
            "path": "BarangGabay/" + path.relative_to(ROOT).as_posix(),
            "bytes": len(content),
            "sha256": hashlib.sha256(content).hexdigest(),
        })
    manifest = {
        "project": "BarangGabay", "format": 1,
        "vendor_included": not args.without_vendor,
        "exclusions": [
            "Live .env and credentials", "Git history and editor state", "Database dumps and live records",
            "Uploads, logs, backups, sessions and caches", "Personal payment QR image",
            "Historical debugging scripts and the TRUNCATE-based DemoDataSeeder",
        ],
        "notes": [
            "Source file bytes are preserved; no application source is silently rewritten for this ZIP.",
            "The existing application's demo defaults remain in source. Configure your own settings before deployment.",
            "Only repository language datasets are included; no database dictionary export is performed.",
        ],
        "files": entries,
    }
    if args.dry_run:
        print(json.dumps({"files": len(files), "uncompressed_bytes": sum(x["bytes"] for x in entries), "output": str(output)}, indent=2))
        return
    required = [
        "docs/final-submission/INSTALLATION.md",
        "docs/final-submission/VERIFICATION.md",
        "docs/final-submission/BarangGabay_System_Screenshots.pdf",
        "tools/final-submission/seed-demo.php",
        "tools/final-submission/demo-config.php",
        "tools/final-submission/demo-router.php",
        "phpunit.database.xml.dist",
        "tests/bootstrap-database.php",
    ]
    missing = [name for name in required if ROOT / name not in files]
    if missing:
        raise SystemExit("Required submission files missing: " + ", ".join(missing))
    pdf = ROOT / "docs/final-submission/BarangGabay_System_Screenshots.pdf"
    if pdf.stat().st_size >= 7_000_000:
        raise SystemExit("Screenshot PDF exceeds the assignment's 7 MB limit.")
    output.parent.mkdir(parents=True, exist_ok=True)
    manifest_bytes = (json.dumps(manifest, ensure_ascii=False, indent=2) + "\n").encode("utf-8")
    with ZipFile(output, "w", compression=ZIP_DEFLATED, compresslevel=9) as archive:
        for path, entry in zip(files, entries):
            archive.write(path, entry["path"])
        archive.writestr("BarangGabay/PACKAGE_MANIFEST.json", manifest_bytes)
        # Fresh runtime folders, with no data copied from the working installation.
        for folder in ("public/uploads", "storage/logs", "storage/backups"):
            archive.writestr(f"BarangGabay/{folder}/.gitkeep", "")
    with ZipFile(output) as archive:
        error = archive.testzip()
        if error:
            raise SystemExit(f"Archive integrity check failed: {error}")
        for entry in entries:
            if hashlib.sha256(archive.read(entry["path"])).hexdigest() != entry["sha256"]:
                raise SystemExit(f"Archive checksum mismatch: {entry['path']}")
    digest = hashlib.sha256(output.read_bytes()).hexdigest()
    output.with_suffix(".zip.sha256").write_text(f"{digest}  {output.name}\n", encoding="ascii")
    output.with_suffix(".manifest.json").write_bytes(manifest_bytes)
    print(json.dumps({"archive": str(output), "bytes": output.stat().st_size, "files": len(files), "sha256": digest}, indent=2))


if __name__ == "__main__":
    main()
