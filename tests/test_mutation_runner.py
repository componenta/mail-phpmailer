"""Ensure the independent mutation runner never credits broken fixtures."""
import unittest

from mutate_integration import classify_result


class MutationRunnerTest(unittest.TestCase):
    def test_only_assertion_failure_counts_as_kill(self):
        for failures in [1, 2, 17]:
            self.assertEqual(classify_result(1, f"Ran 1 test in 0.123s\n\nFAILED (failures={failures})\n"), "killed")

    def test_errors_and_mixed_errors_are_invalid(self):
        for summary in ["FAILED (errors=1)", "FAILED (failures=1, errors=1)",
                        "FAILED (failures=1, skipped=1)", "OK (skipped=1)"]:
            with self.subTest(summary=summary):
                self.assertTrue(classify_result(1, f"Ran 1 test in 0.123s\n\n{summary}\n").startswith("invalid"))

    def test_missing_or_unexpected_test_selection_is_invalid(self):
        for count in ["0 tests", "2 tests"]:
            self.assertTrue(classify_result(1, f"Ran {count} in 0.123s\nFAILED (failures=1)\n").startswith("invalid"))
        self.assertTrue(classify_result(1, "FAILED (failures=1)").startswith("invalid"))

    def test_fixture_failures_and_timeouts_are_never_kills(self):
        for marker in ["SMTP fixture failed:", "PHP Fatal error", "subprocess.TimeoutExpired"]:
            self.assertTrue(classify_result(1, f"{marker}\nRan 1 test in 0.123s\nFAILED (failures=1)\n").startswith("invalid"))

    def test_successful_test_means_survivor(self):
        self.assertEqual(classify_result(0, "Ran 1 test in 0.123s\n\nOK\n"), "survived")
        self.assertTrue(classify_result(0, "Ran 1 test in 0.123s\n\nOK (skipped=1)\n").startswith("invalid"))


if __name__ == "__main__":
    unittest.main()
