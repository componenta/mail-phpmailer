"""Targeted, behavior-based SMTP fault mutations in an isolated checkout.

This complements the general Pest mutation run; its denominator is only the
explicit mutations below, not all possible mutations in the adapter.
"""
import json
import pathlib
import re
import shutil
import subprocess
import sys
import tempfile

ROOT = pathlib.Path(__file__).resolve().parent.parent
SMTP = "src/SmtpMailer.php"
TRANSACTION = "src/Internal/SmtpTransaction.php"
CHECKED = "src/Internal/CheckedSmtp.php"
TLS = "src/Internal/TlsPolicy.php"
REPLY = "src/Internal/Reply.php"
READER = "src/Internal/ReplyReader.php"
HEADER = "src/Internal/MimeMessage.php"
WRITER = "src/Internal/HeaderWriter.php"

# name, source, exact original, replacement, integration regression test.
MUTANTS = [
    ("ignore_buffered_command_boundary", CHECKED, "throw new Exception('Unexpected buffered SMTP response.');", "return;", "test_buffered_unsolicited_replies_do_not_authorize_later_commands"),
    ("ignore_explicit_envelope", SMTP, "$envelope ??= $message->envelope();", "$envelope = $message->envelope();", "test_explicit_envelope_with_empty_reverse_path"),
    ("replace_null_reverse_path", TRANSACTION, "$envelope->sender->email ?? ''", "$envelope->sender->email ?? $envelope->recipients[0]->email", "test_explicit_envelope_with_empty_reverse_path"),
    ("classify_legacy_rcpt_552_as_permanent", TRANSACTION, "$code === 552 ? RecipientStatus::TemporaryFailure : Reply::rejection($code)", "Reply::rejection($code)", "test_legacy_rcpt_552_is_retryable_but_other_552_replies_are_permanent"),
    ("forget_rcpt_rejection", TRANSACTION, "$statuses[$recipient->email] = $rejection;", "$statuses[$recipient->email] = RecipientStatus::Accepted;", "test_partial_recipients"),
    ("overwrite_prior_rejection_on_shutdown", TRANSACTION, "return self::result($envelope, $statuses, RecipientStatus::TemporaryFailure);", "return self::result($envelope, [], RecipientStatus::TemporaryFailure);", "test_forwarded_recipient_and_prior_rejection_on_session_shutdown", 0),
    ("send_data_with_no_recipients", TRANSACTION, "if ($pending === []) {", "if (false) {", "test_all_rejected_does_not_send_data"),
    ("accept_rejected_mail_from", TRANSACTION, "$rejection ?? RecipientStatus::TemporaryFailure", "RecipientStatus::Accepted", "test_mail_from_and_data_rejections"),
    ("drop_transport_id", TRANSACTION, "$transportId = $id;", "$transportId = null;", "test_known_data_acceptance_survives_quit_failure_and_bad_transaction_id"),
    ("allow_malformed_transaction_id", TRANSACTION, "is_string($id) && preg_match('/\\A[\\x21-\\x7e]{1,256}\\z/D', $id) === 1", "is_string($id)", "test_known_data_acceptance_survives_quit_failure_and_bad_transaction_id"),
    ("mark_missing_final_reply_retryable", CHECKED, "(Reply::rejection($code) ?? RecipientStatus::Unknown)", "(Reply::rejection($code) ?? RecipientStatus::TemporaryFailure)", "test_lost_or_truncated_final_reply_is_unknown_only_for_pending_recipients"),
    ("mark_missing_data_prompt_unknown", CHECKED, "Reply::rejection($code) ?? RecipientStatus::TemporaryFailure;", "Reply::rejection($code) ?? RecipientStatus::Unknown;", "test_disconnect_or_truncated_reply_before_data_body_is_safe_to_retry"),
    # The former accept_truncated_reply mutation is now equivalent on the
    # production path: ReplyReader refuses malformed framing before PHPMailer
    # computes $ok. Keep all truncated-reply regressions and mutate the actual
    # new resource boundaries instead. The general Pest run remains unfiltered.
    ("accept_oversized_reply_line", READER, "private const MAX_LINE_BYTES = 512;", "private const MAX_LINE_BYTES = 513;", "test_oversized_final_reply_is_not_acceptance"),
    ("accept_excessive_multiline_reply", READER, "private const MAX_LINES = 128;", "private const MAX_LINES = 129;", "test_excessive_multiline_reply_aborts_without_fallback_or_mail"),
    ("classify_5xx_as_temporary", REPLY, "return RecipientStatus::PermanentFailure;", "return RecipientStatus::TemporaryFailure;", "test_partial_recipients"),
    ("unconditional_helo_fallback", CHECKED, "if (!in_array($this->replyCode(), [500, 502, 504], true)) {", "if (false) {", "test_ehlo_fallback_only_for_complete_command_rejection"),
    ("skip_smtputf8_capability", SMTP, "if ($utf8 && (!$smtp->getServerExt('SMTPUTF8') || !$smtp->getServerExt('8BITMIME'))) {", "if (false) {", "test_smtputf8_capability"),
    ("omit_8bitmime_parameter", CHECKED, "$commandstring .= ' BODY=8BITMIME';", "", "test_smtputf8_capability"),
    ("downgrade_starttls", SMTP, "if ($config->encryption === Encryption::StartTls) {", "if ($config->encryption === Encryption::StartTls && $smtp->getServerExt('STARTTLS')) {", "test_starttls_never_downgrades"),
    ("disable_peer_verification", TLS, "'verify_peer' => true", "'verify_peer' => false", "test_tls_authentication_and_certificate_validation"),
    ("disable_hostname_verification", TLS, "'verify_peer_name' => true", "'verify_peer_name' => false", "test_tls_authentication_and_certificate_validation"),
    ("skip_auth_challenge_validation", CHECKED, "$ok && $code === 334 && !AuthChallenge::isValid($this->last_reply)", "false", "test_auth_challenges_are_checked_at_every_exchange_step"),
    ("omit_invalid_auth_cancellation", CHECKED, "parent::sendCommand('AUTH cancel', '*', 501);", "", "test_auth_challenges_are_checked_at_every_exchange_step"),
    ("reject_valid_extended_auth_challenge", READER, "private const MAX_AUTH_LINE_BYTES = 12288;", "private const MAX_AUTH_LINE_BYTES = 512;", "test_long_cram_md5_challenge_is_supported_only_during_auth"),
    ("ignore_authentication_rejection", SMTP, "|| !$smtp->authenticate($config->credentials->username, $config->credentials->password())", "|| (!$smtp->authenticate($config->credentials->username, $config->credentials->password()) && false)", "test_tls_authentication_and_certificate_validation"),
    ("authenticate_after_legacy_helo", SMTP, "!is_string($smtp->getServerExt('EHLO'))", "false", "test_mixed_case_ehlo_extensions_and_auth_after_helo"),
    ("interpret_helo_text_as_extensions", CHECKED, "$normalized = explode(\"\\r\\n\", $original ?? '', 2)[0];", "$normalized = $original ?? '';", "test_multiline_helo_never_advertises_smtp_extensions"),
    ("keep_case_sensitive_ehlo_keywords", CHECKED, "strtoupper($match[2])", "$match[2]", "test_mixed_case_ehlo_extensions_and_auth_after_helo"),
    ("drop_sender_header", HEADER, "return $prefix . $headers;", "return $headers;", "test_success_mime_bcc_and_duplicate_binary_attachments"),
    ("expose_blind_recipient_in_header", HEADER, "return $prefix . $headers;", "return $prefix . $headers . $this->addrAppend('X-Blind', $this->bcc);", "test_success_mime_bcc_and_duplicate_binary_attachments"),
    ("drop_attachment_content", HEADER, "$this->encodeString($attachment->content, self::ENCODING_BASE64)", "$this->encodeString('', self::ENCODING_BASE64)", "test_success_mime_bcc_and_duplicate_binary_attachments"),
    ("truncate_subject", HEADER, "HeaderWriter::text($name, $this->message->subject)", "HeaderWriter::text($name, substr($this->message->subject, 0, 20))", "test_long_unicode_and_ascii_headers_round_trip"),
    ("drop_reply_to", HEADER, "$this->ReplyTo = self::pairs($message->replyTo);", "$this->ReplyTo = [];", "test_success_mime_bcc_and_duplicate_binary_attachments"),
]


def run(root, test=None):
    cmd = [sys.executable, "tests/integration.py"]
    if test:
        cmd.append("Integration." + test)
    return subprocess.run(cmd, cwd=root, text=True, capture_output=True, timeout=90)


def classify_result(returncode, output):
    """Only an actual assertion failure of the selected test counts as a kill."""
    if any(marker in output for marker in [
        "SMTP fixture failed:", "subprocess.TimeoutExpired", "subprocess.CalledProcessError",
        "PHP Fatal error", "PHP Parse error", "Failed to import test module",
    ]):
        return "invalid (fixture/runtime)"
    if not re.search(r"^Ran 1 test in [0-9.]+s$", output, re.MULTILINE):
        return "invalid (test selection)"
    if returncode == 0 and re.search(r"^OK$", output, re.MULTILINE):
        return "survived"
    # unittest reports errors separately from assertion failures. Neither
    # a crashed test nor a mixed assertion failure + infrastructure error
    # constitutes evidence that the behavioral regression was detected.
    if returncode == 1 and re.search(r"^FAILED \(failures=[1-9][0-9]*\)$", output, re.MULTILINE):
        return "killed"
    return "invalid (unexpected exit)"


def main():
    with tempfile.TemporaryDirectory(prefix="mail-smtp-mutants-") as directory:
        root = pathlib.Path(directory)
        for name in ["src", "tests", "vendor"]:
            shutil.copytree(ROOT / name, root / name)
        baseline = run(root)
        if baseline.returncode or not re.search(r"^OK$", baseline.stdout + baseline.stderr, re.MULTILINE):
            raise SystemExit("Baseline integration suite failed:\n" + baseline.stdout + baseline.stderr)
        results = {}
        for item in MUTANTS:
            name, relative, original, replacement, test, *indices = item
            path = root / relative
            source = path.read_text()
            count = source.count(original)
            if indices:
                index = indices[0]
                if count <= index:
                    raise SystemExit(f"Stale mutation {name}: {count} matches")
                start = -1
                for _ in range(index + 1):
                    start = source.index(original, start + 1)
                changed = source[:start] + replacement + source[start + len(original):]
            else:
                if count != 1:
                    raise SystemExit(f"Stale mutation {name}: expected exactly one match, found {count}")
                changed = source.replace(original, replacement, 1)
            if changed == source:
                raise SystemExit(f"Mutation {name} made no change")
            path.write_text(changed)
            try:
                lint = subprocess.run(["php", "-l", str(path)], text=True, capture_output=True)
                if lint.returncode:
                    results[name] = "invalid (syntax)"
                else:
                    result = run(root, test)
                    output = result.stdout + result.stderr
                    results[name] = classify_result(result.returncode, output)
                    if results[name] != "killed":
                        print(output, flush=True)
            except subprocess.TimeoutExpired:
                results[name] = "invalid (timeout)"
            finally:
                path.write_text(source)
            print(f"{name}: {results[name]}", flush=True)
        killed = list(results.values()).count("killed")
        print(json.dumps({"targeted_mutants": len(results), "killed": killed, "results": results}, indent=2))
        return 0 if killed == len(MUTANTS) else 1


if __name__ == "__main__":
    raise SystemExit(main())
