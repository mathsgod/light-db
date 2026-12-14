#!/usr/bin/env python3
"""Measure single-record Get() with and without cached MySQL metadata."""

import argparse
import json
import math
import os
from pathlib import Path
import random
import statistics
import subprocess


def distribution(values):
    ordered = sorted(values)
    return {
        "median": statistics.median(ordered),
        "p95": ordered[math.ceil(0.95 * len(ordered)) - 1],
    }


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("rounds", type=int, nargs="?", default=50)
    parser.add_argument("rows", type=int, nargs="?", default=10000)
    args = parser.parse_args()
    if args.rounds < 3 or not 1 <= args.rows <= 1000000:
        parser.error("Use at least 3 rounds and 1..1000000 rows.")

    bench = Path(__file__).resolve().parent
    if not (bench.parent.parent / "vendor/autoload.php").is_file():
        parser.error("Install Composer dependencies first.")
    env = dict(os.environ, BENCH_ROWS=str(args.rows))
    env.setdefault("LIGHT_DB_QUERY_BENCH_PORT", "33392")
    compose = [
        "docker", "compose", "-p", f"light-db-get-bench-{os.getpid()}",
        "-f", str(bench / "compose.yaml"),
    ]
    php = ["php", "-d", "opcache.enable_cli=0", str(bench / "benchmark.php")]

    def run_json(command):
        return json.loads(subprocess.check_output(command, env=env, text=True))

    modes = ("cold", "new-database", "metadata-ready", "reused-database")
    rng = random.Random(20261214)
    samples = []
    subprocess.run(["docker", "info", "--format", "{{.ServerVersion}}"], check=True, env=env)
    try:
        subprocess.run(compose + ["up", "-d", "--wait", "--wait-timeout", "150"], check=True, env=env)
        seed = run_json(php + ["seed"])
        print(json.dumps(seed), flush=True)
        for round_number in range(1, args.rounds + 1):
            for mode in rng.sample(modes, len(modes)):
                sample = run_json(php + ["get-worker", mode])
                samples.append(dict(sample, round=round_number))
    finally:
        subprocess.run(compose + ["down", "--volumes"], check=True, env=env)

    summary = {}
    for mode in modes:
        group = [s for s in samples if s["mode"] == mode]
        row = {
            "get_ms": distribution([s["get_ms"] for s in group]),
            "get_pdo_calls": sorted({s["get_pdo_calls"] for s in group}),
        }
        if mode == "metadata-ready":
            row["metadata_ms"] = distribution([s["metadata"]["ms"] for s in group])
            row["metadata_pdo_calls"] = sorted({s["metadata"]["pdo_calls"] for s in group})
        summary[mode] = row

    result = dict(seed, rounds=args.rounds, summary=summary, samples=samples)
    output = bench / f"results-get-{args.rows}.json"
    output.write_text(json.dumps(result, indent=2) + "\n")
    print(json.dumps(summary, indent=2))
    print(f"Results: {output}")


if __name__ == "__main__":
    main()
