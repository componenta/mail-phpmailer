import unittest

from check_mutation_score import parse_counts, passes


class StrictMutationScoreTest(unittest.TestCase):
    def test_timeouts_do_not_count_as_detected(self):
        counts = parse_counts("  Mutations: 61 untested, 14 uncovered, 18 timeout, 700 tested\n")
        self.assertFalse(passes(counts))

    def test_exact_boundary_and_color(self):
        self.assertTrue(passes(parse_counts("\x1b[32m  Mutations: 10 untested, 90 tested\x1b[0m\n")))
        self.assertFalse(passes(parse_counts("Mutations: 1001 uncovered, 8999 tested")))
        self.assertTrue(passes(parse_counts("Mutations: 100 tested")))

    def test_invalid_or_missing_summaries_fail_closed(self):
        for log in [
            "", "Mutations: 0 tested", "Mutations: 10 timeout",
            "Mutations: 100 tested, 1 unexpected",
            "Mutations: 10 tested, 90 tested",
            "Mutations: 100 tested\nMutations: 100 tested",
            "Mutations: 100 tested, garbage",
        ]:
            with self.subTest(log=log), self.assertRaises(ValueError):
                parse_counts(log)


if __name__ == "__main__":
    unittest.main()
