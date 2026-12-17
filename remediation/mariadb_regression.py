"""Run only against a fresh temporary MariaDB on the local loopback address."""
import argparse
import os
from pathlib import Path
import secrets
import socket
import subprocess
import sys
import tempfile
import time

parser = argparse.ArgumentParser()
parser.add_argument("--bin", type=Path, required=True, help="MariaDB Windows bin directory")
parser.add_argument("--php", type=Path, required=True)
parser.add_argument("--output", type=Path, required=True)
args = parser.parse_args()
root = Path(__file__).resolve().parent
password = secrets.token_hex(24)
flags = getattr(subprocess, "CREATE_NO_WINDOW", 0)
with tempfile.TemporaryDirectory(prefix="rgr-mariadb-db-") as tmp:
    data = Path(tmp) / "data"
    subprocess.run([str(args.bin / "mariadb-install-db.exe"), "--datadir=" + str(data),
                    "--password=" + password], check=True, stdout=subprocess.DEVNULL, creationflags=flags)
    with socket.socket() as chooser:
        chooser.bind(("127.0.0.1", 0))
        port = chooser.getsockname()[1]
    with (Path(tmp) / "db-log.txt").open("w") as log:
        server = subprocess.Popen([str(args.bin / "mariadbd.exe"), "--no-defaults",
                                   "--datadir=" + str(data), "--bind-address=127.0.0.1", "--port=" + str(port),
                                   "--console"], stdout=log, stderr=log, creationflags=flags)
        client = [str(args.bin / "mariadb.exe"), "--no-defaults", "--host=127.0.0.1", "--port=" + str(port),
                  "--user=root", "--connect-timeout=2", "--skip-ssl"]
        env = dict(os.environ, MYSQL_PWD=password)
        try:
            for attempt in range(30):
                if server.poll() is not None:
                    raise RuntimeError("The temporary database did not start.")
                status = subprocess.run(client + ["--execute=SELECT 1"], env=env, stdout=subprocess.DEVNULL,
                                        stderr=subprocess.PIPE, creationflags=flags)
                if status.returncode == 0:
                    break
                time.sleep(.25)
            else:
                raise TimeoutError(status.stderr.decode(errors="replace"))
            listen = subprocess.check_output(client+["-N","--execute=SELECT @@bind_address"], env=env,
                                             creationflags=flags).decode().strip()
            if listen != "127.0.0.1":
                raise RuntimeError("Unexpected bind address.")
            subprocess.run(client + ["--execute=CREATE DATABASE rgr_test CHARACTER SET utf8mb4"], env=env,
                           check=True, creationflags=flags)
            test_env = dict(os.environ, RGR_DB_USER="root", RGR_DB_PASSWORD=password, RGR_DB_NAME="rgr_test",
                            RGR_DB_PORT=str(port))
            subprocess.run([sys.executable, str(root / "run.py"), "--php", str(args.php),
                            "--output", str(args.output)], env=test_env, check=True)
        finally:
            if server.poll() is None:
                subprocess.run(client + ["--execute=SHUTDOWN"], env=env, timeout=8, stdout=subprocess.DEVNULL,
                               stderr=subprocess.DEVNULL, creationflags=flags)
                try:
                    server.wait(timeout=8)
                except subprocess.TimeoutExpired:
                    server.terminate()
                    server.wait(timeout=8)

