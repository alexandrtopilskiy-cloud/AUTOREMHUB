import os
from pathlib import Path
import subprocess
import tarfile
import tempfile
import unittest


SCRIPT = Path(__file__).resolve().parents[1] / "remote-deploy.sh"
REVISION = "a" * 40


class RemoteDeployTest(unittest.TestCase):
    def run_deploy(self, fail_command=""):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            base = root / "app"
            for name in ["uploads", "shared/storage", "releases/old", "bin", "package/api/bootstrap/cache"]:
                (base / name).mkdir(parents=True, exist_ok=True)
            (base / "shared/.env").touch()
            (base / "package/api/artisan").touch()
            (base / "package/REVISION").write_text(REVISION)
            (base / "current").symlink_to(base / "releases/old")
            archive = base / "uploads/new.tar.gz"
            with tarfile.open(archive, "w:gz") as output:
                for child in (base / "package").iterdir():
                    output.add(child, arcname=child.name)
            sudo = base / "bin/sudo"
            sudo.write_text("""#!/usr/bin/env bash
set -euo pipefail
if [[ "$*" == *'systemctl reload'* ]]; then
    echo reload >> "$DEPLOY_TEST_LOG"
    exit 0
fi
shift 3
exec "$@"
""")
            php = base / "bin/php"
            php.write_text("""#!/usr/bin/env bash
set -euo pipefail
command="$2"
echo "$command" >> "$DEPLOY_TEST_LOG"
if [[ "$command" == queue:restart || "$command" == edo:queue-check ]]; then
    test "$(readlink -f "$DEPLOY_TEST_BASE/current")" = "$DEPLOY_TEST_BASE/releases/new"
fi
if [[ "$command" == edo:queue-check ]]; then
    [[ "$*" == *'--queue=edo --timeout=90 --revision='* ]]
fi
[[ "$command" != "$DEPLOY_TEST_FAIL" ]]
""")
            sudo.chmod(0o755)
            php.chmod(0o755)
            chgrp = base / "bin/chgrp"
            chgrp.write_text("#!/usr/bin/env bash\nexit 0\n")
            chgrp.chmod(0o755)
            log = base / "commands.log"
            environment = dict(os.environ, PATH=f"{base / 'bin'}:{os.environ['PATH']}",
                               DEPLOY_TEST_LOG=str(log), DEPLOY_TEST_BASE=str(base),
                               DEPLOY_TEST_FAIL=fail_command)
            result = subprocess.run(["bash", str(SCRIPT), str(base), "new"],
                                    env=environment, capture_output=True, text=True)
            return result, log.read_text().splitlines() if log.exists() else []

    def test_restart_and_edo_probe_run_after_switching_current(self):
        result, calls = self.run_deploy()
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertEqual(["migrate", "sto:schema-cache", "config:cache", "route:cache", "reload",
                          "queue:restart", "edo:queue-check"], calls)
        self.assertIn(f"Готово: {REVISION}", result.stdout)

    def test_restart_failure_fails_the_deploy(self):
        result, calls = self.run_deploy("queue:restart")
        self.assertNotEqual(0, result.returncode)
        self.assertNotIn("edo:queue-check", calls)
        self.assertNotIn("Готово:", result.stdout)

    def test_no_current_release_worker_fails_the_deploy(self):
        result, calls = self.run_deploy("edo:queue-check")
        self.assertNotEqual(0, result.returncode)
        self.assertEqual("edo:queue-check", calls[-1])
        self.assertNotIn("Готово:", result.stdout)


if __name__ == "__main__":
    unittest.main()
