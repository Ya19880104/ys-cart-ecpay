"""Run the logistics notification test with at most two PHP processes."""

import argparse
from concurrent.futures import ThreadPoolExecutor
import json
from pathlib import Path
import subprocess
import tempfile


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", required=True)
    parser.add_argument("--evidence-root", type=Path, required=True)
    parser.add_argument("--temp-dir", default=tempfile.gettempdir())
    args = parser.parse_args()

    tests = Path(__file__).resolve().parent
    source = tests.parents[1]
    suite = tests / "v087_logistics_notify_nolock_behavior.php"
    probe = tests / "fixtures/v087_logistics_notify_probe.php"
    evidence = args.evidence_root.resolve()
    workers_dir = evidence / "competing-workers"
    evidence.mkdir()
    workers_dir.mkdir()

    php = [args.php, "-n", "-d", f"sys_temp_dir={args.temp_dir}"]
    state = workers_dir / "state.json"
    with state.open("xb") as output:
        subprocess.run([*php, str(suite), "--emit-initial-state"],
                       stdout=output, stdin=subprocess.DEVNULL, check=True, timeout=120)

    def run_worker(worker):
        command = [*php, str(probe), f"--source-root={source.as_posix()}",
                   f"--state-file={state.as_posix()}", "--scenario=normal", f"--worker={worker}"]
        with (workers_dir / f"worker-{worker}.stdout.txt").open("xb") as stdout, \
                (workers_dir / f"worker-{worker}.stderr.txt").open("xb") as stderr:
            result = subprocess.run(command, stdout=stdout, stderr=stderr,
                                    stdin=subprocess.DEVNULL, timeout=120)
        return result.returncode

    names = ("A", "B")
    with ThreadPoolExecutor(max_workers=len(names)) as executor:
        exits = dict(zip(names, executor.map(run_worker, names)))
    (workers_dir / "worker-exits.json").write_text(json.dumps(exits), encoding="utf-8")

    result = subprocess.run([*php, str(suite), "--two-slot",
                             f"--source-root={source.as_posix()}",
                             f"--fixture-root={(evidence / 'serial').as_posix()}",
                             f"--competing-workers-dir={workers_dir.as_posix()}"],
                            stdin=subprocess.DEVNULL, timeout=120)
    return result.returncode


if __name__ == "__main__":
    raise SystemExit(main())
