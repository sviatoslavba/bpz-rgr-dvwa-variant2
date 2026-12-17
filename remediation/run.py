"""Apply the defensive patch to a disposable copy and exercise its PHP handlers."""
import argparse
import hashlib
import json
from pathlib import Path
import shutil
import subprocess
import tempfile

root = Path(__file__).resolve().parent
parser = argparse.ArgumentParser()
parser.add_argument("--php", required=True, type=Path)
parser.add_argument("--output", type=Path)
args = parser.parse_args()
patch = root / "dvwa-protection.patch"
with tempfile.TemporaryDirectory(prefix="rgr-fix-") as temp:
    stage = Path(temp) / "dvwa"
    shutil.copytree(root.parent / "dvwa", stage, ignore=shutil.ignore_patterns(".git"))
    targets = [s[6:] for s in patch.read_text("utf-8").splitlines() if s.startswith("+++ b/")]
    for target in targets:
        f = stage / target
        if f.exists():
            f.write_bytes(f.read_bytes().replace(b"\r\n", b"\n"))
    subprocess.run(["git", "apply", "--check", str(patch)], cwd=stage, check=True)
    subprocess.run(["git", "apply", str(patch)], cwd=stage, check=True)
    php = [str(args.php), "-n", "-d", "extension_dir=" + str(args.php.parent / "ext"),
           "-d", "extension=sqlite3", "-d", "extension=mysqli"]
    for target in targets:
        subprocess.run(php + ["-l", str(stage / target)], check=True, stdout=subprocess.DEVNULL)
    shutil.copy(stage / "config/config.inc.php.dist", stage / "config/config.inc.php")
    run = subprocess.run(php + [str(root / "regression.php"), str(stage)], capture_output=True)
    if run.returncode:
        raise SystemExit((run.stderr + run.stdout).decode("utf-8", "replace").encode("ascii", "backslashreplace").decode())
    data = json.loads(run.stdout.decode("utf-8"))
    data.update({"php_lint_files": targets, "patch_sha256": hashlib.sha256(patch.read_bytes()).hexdigest()})
    result = json.dumps(data, ensure_ascii=False, indent=2)
    if args.output:
        args.output.write_text(result + "\n", encoding="utf-8")
    print(result)

