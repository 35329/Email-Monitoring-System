#!/bin/sh
# Creates a throwaway virtual environment and checks that every backend package installs
# and imports on this host. Packages with compiled parts (cryptography, argon2-cffi) need
# binary wheels when gcc is missing, so this is the check most likely to fail on old hosts.
#
# Usage: sh check_packages.sh [/path/to/python3]
# Default interpreter: python3 on PATH. Pass the highest version preflight.py listed.
# Removes nothing outside ./.preflight-venv. Delete that folder afterwards.

PY="${1:-python3}"
DIR="$(cd "$(dirname "$0")" && pwd)"
VENV="$DIR/.preflight-venv"
LOG="$DIR/packages-report.txt"

{
  echo "== interpreter"
  "$PY" --version || { echo "FAIL: $PY not runnable"; exit 1; }

  echo "== create venv at $VENV"
  if ! "$PY" -m venv "$VENV"; then
    echo "FAIL: python -m venv failed. If cPanel has 'Setup Python App', create the venv there."
    exit 1
  fi
  . "$VENV/bin/activate"

  echo "== upgrade pip"
  python -m pip install --upgrade pip 2>&1 | tail -n 2

  echo "== install (prefer binary wheels)"
  python -m pip install --prefer-binary -r "$DIR/requirements-preflight.txt"
  STATUS=$?

  echo "== import each package"
  python - <<'EOF'
import importlib
mods = ["flask", "sqlalchemy", "alembic", "pymysql", "cryptography", "argon2", "pydantic",
        "email_validator", "dns"]
failed = 0
for name in mods:
    try:
        m = importlib.import_module(name)
        print("PASS %-16s %s" % (name, getattr(m, "__version__", "")))
    except Exception as exc:
        failed += 1
        print("FAIL %-16s %s: %s" % (name, type(exc).__name__, exc))

# The compiled parts must actually work, not just import.
try:
    from cryptography.fernet import Fernet
    f = Fernet(Fernet.generate_key())
    assert f.decrypt(f.encrypt(b"probe")) == b"probe"
    print("PASS fernet roundtrip")
except Exception as exc:
    failed += 1
    print("FAIL fernet roundtrip: %s" % exc)
try:
    from argon2 import PasswordHasher
    ph = PasswordHasher()
    assert ph.verify(ph.hash("probe"), "probe")
    print("PASS argon2id hash/verify")
except Exception as exc:
    failed += 1
    print("FAIL argon2id: %s" % exc)
print("RESULT: %s" % ("all packages usable" if not failed else "%d failures" % failed))
EOF
  echo "== pip install exit status: $STATUS"
} 2>&1 | tee "$LOG"

echo "Report written to $LOG"
