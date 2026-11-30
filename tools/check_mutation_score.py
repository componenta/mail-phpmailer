"""Fail closed unless at least 90% of all Pest mutations were tested.

Timeouts, uncovered mutations and surviving mutations remain in the
denominator, but never count as detected by tests.
"""
import pathlib
import re
import sys

MIN_PERCENT = 90
KINDS = {"tested", "untested", "uncovered", "timeout"}


def parse_counts(log: str) -> dict[str, int]:
    clean = re.sub(r"\x1b\[[0-?]*[ -/]*[@-~]", "", log)
    summaries = re.findall(r"^[ \t]*Mutations:[ \t]*(.+?)[ \t]*$", clean, re.MULTILINE)
    if len(summaries) != 1:
        raise ValueError("Expected exactly one mutation summary.")
    counts = {}
    for entry in summaries[0].split(","):
        match = re.fullmatch(r"\s*(\d+)\s+([a-z]+)\s*", entry)
        if not match:
            raise ValueError("Unrecognized mutation count.")
        count, kind = match.groups()
        if kind not in KINDS or kind in counts:
            raise ValueError("Unknown or repeated mutation category.")
        counts[kind] = int(count)
    if "tested" not in counts or sum(counts.values()) == 0:
        raise ValueError("No nonempty mutation result.")
    return counts


def passes(counts: dict[str, int]) -> bool:
    # Integer arithmetic avoids rounding 89.995% up to a passing 90%.
    return counts["tested"] * 100 >= MIN_PERCENT * sum(counts.values())


def main() -> int:
    if len(sys.argv) != 2:
        print("Usage: check_mutation_score.py <Pest log>", file=sys.stderr)
        return 2
    try:
        counts = parse_counts(pathlib.Path(sys.argv[1]).read_text(encoding="utf-8"))
    except (OSError, UnicodeError, ValueError) as error:
        print(f"Invalid mutation result: {error}", file=sys.stderr)
        return 2
    total = sum(counts.values())
    print(f"Strict mutation score: {counts['tested']}/{total} ({100 * counts['tested'] / total:.2f}%)")
    print(f"Timeouts excluded from detected count: {counts.get('timeout', 0)}")
    if not passes(counts):
        print(f"Strict mutation threshold of {MIN_PERCENT}% not reached.", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
