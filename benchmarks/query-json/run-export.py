#!/usr/bin/env python3
"""Compare three MySQL-to-CSV export paths on Linux."""

import argparse
import hashlib
import json
import os
from pathlib import Path
import random
import statistics
import subprocess
import sys


def expected_checksum(rows):
    digest = hashlib.sha256()
    for user_id in range(1, rows + 1):
        # PHP fputcsv quotes fields containing spaces, leaving this email unquoted.
        digest.update(f'{user_id},"User {user_id}",user{user_id}@example.test\n'.encode())
    return digest.hexdigest()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("rounds", type=int, nargs="?", default=10)
    parser.add_argument("rows", type=int, nargs="?", default=100000)
    args = parser.parse_args()
    if args.rounds < 3 or not 1 <= args.rows <= 1000000:
        parser.error("Use at least 3 rounds and 1..1000000 rows.")
    if sys.platform != "linux":
        parser.error("Peak RSS reporting requires Linux.")

    bench = Path(__file__).resolve().parent
    if not (bench.parent.parent / "vendor/autoload.php").is_file():
        parser.error("Install Composer dependencies first.")
    env = dict(os.environ, BENCH_ROWS=str(args.rows))
    env.setdefault("LIGHT_DB_QUERY_BENCH_PORT", "33393")
    compose = [
        "docker", "compose", "-p", f"light-db-export-bench-{os.getpid()}",
        "-f", str(bench / "compose.yaml"),
    ]
    php = ["php", "-d", "opcache.enable_cli=0", str(bench / "benchmark.php")]

    def run_json(command):
        return json.loads(subprocess.check_output(command, env=env, text=True))

    modes = ("models", "readonly-cursor", "projected-stream")
    rng = random.Random(20261214)
    checksum = expected_checksum(args.rows)
    samples = []
    subprocess.run(["docker", "info", "--format", "{{.ServerVersion}}"], check=True, env=env)
    try:
        subprocess.run(compose + ["up", "-d", "--wait", "--wait-timeout", "150"], check=True, env=env)
        seed = run_json(php + ["seed"])
        print(json.dumps(seed), flush=True)
        for round_number in range(1, args.rounds + 1):
            for mode in rng.sample(modes, len(modes)):
                sample = run_json(php + ["export-worker", mode])
                if sample["checksum"] != checksum:
                    raise RuntimeError(f"CSV output mismatch for {mode} in round {round_number}")
                samples.append(dict(sample, round=round_number))
            print(f"Completed {round_number}/{args.rounds} rounds", flush=True)
    finally:
        subprocess.run(compose + ["down", "--volumes"], check=True, env=env)

    summary = {}
    metrics = ("first_ms", "total_ms", "peak_rss_mib", "php_peak_mib", "pdo_calls")
    for mode in modes:
        group = [s for s in samples if s["mode"] == mode]
        summary[mode] = {key: statistics.median(s[key] for s in group) for key in metrics}

    result = dict(seed, rounds=args.rounds, checksum=checksum, summary=summary, samples=samples)
    output = bench / f"results-export-{args.rows}.json"
    output.write_text(json.dumps(result, indent=2) + "\n")
    print(json.dumps(summary, indent=2))
    print(f"Results: {output}")


if __name__ == "__main__":
    main()
