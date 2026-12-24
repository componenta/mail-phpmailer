"""Real loopback SMTP integration tests; no external mail service."""
import base64
import hashlib
import hmac
import email
import email.policy
import email.header
import json
import pathlib
import socket
import ssl
import subprocess
import tempfile
import threading
import unittest

ROOT = pathlib.Path(__file__).resolve().parent.parent


class Server:
    def __init__(self, *, replies=None, final=b"250 2.0.0 Ok: queued as TEST123\r\n",
                 utf8=False, eightbit=True, tls=None, implicit=False, auth=False, data_reply=b"354 go\r\n",
                 ehlo_reply=None, greeting=b"220 test.example.org ESMTP\r\n", auth_ok=True, quit_reply=b"221 bye\r\n", hold_421=False, starttls_reply=b"220 ready\r\n", listener=None, auth_mechanism="PLAIN", auth_challenge=None, password_challenge=b"334 UGFzc3dvcmQ6\r\n", mixed_case_extensions=False, posttls_ehlo_reply=None, helo_reply=b"250 hello\r\n"):
        self.replies = replies or {}
        self.final = final
        self.utf8 = utf8
        self.eightbit = eightbit
        self.tls = tls
        self.implicit = implicit
        self.auth = auth
        self.data_reply = data_reply
        self.ehlo_reply = ehlo_reply
        self.greeting = greeting
        self.auth_ok = auth_ok
        self.auth_mechanism = auth_mechanism
        self.auth_challenge = auth_challenge
        self.password_challenge = password_challenge
        self.mixed_case_extensions = mixed_case_extensions
        self.posttls_ehlo_reply = posttls_ehlo_reply
        self.helo_reply = helo_reply
        self.quit_reply = quit_reply
        self.hold_421 = hold_421
        self.starttls_reply = starttls_reply
        self.commands = []
        self.wire = b""
        self.errors = []
        self.owns_listener = listener is None
        self.sock = listener

    def start(self, host, timeout=5):
        # Match the client's first loopback address. On dual-stack hosts a
        # failed IPv6 attempt can consume the whole SMTP connection budget.
        family, _, _, _, address = socket.getaddrinfo(host, 0, type=socket.SOCK_STREAM)[0]
        if address[0] not in ("127.0.0.1", "::1"):
            raise ValueError("Expected a loopback address")
        self.sock = socket.socket(family, socket.SOCK_STREAM)
        self.sock.bind(address)
        self.sock.listen(1)
        self.sock.settimeout(timeout)
        self.port = self.sock.getsockname()[1]
        self.thread = threading.Thread(target=self.serve, daemon=True)
        self.thread.start()

    def serve(self):
        conn = None
        try:
            conn, _ = self.sock.accept()
            conn.settimeout(5)
            if self.implicit:
                conn = self.tls.wrap_socket(conn, server_side=True)
            stream = conn.makefile("rb")
            conn.sendall(self.greeting)
            if not self.greeting.endswith(b"\r\n"):
                stream.close()
                return
            secure = self.implicit
            while True:
                line = stream.readline()
                if not line:
                    break
                self.commands.append(line)
                upper = line.upper()
                if upper.startswith(b"EHLO"):
                    reply = self.posttls_ehlo_reply if secure and self.posttls_ehlo_reply is not None else self.ehlo_reply
                    if reply is not None:
                        conn.sendall(reply)
                        if not reply.endswith(b"\r\n"):
                            break
                        continue
                    caps = [b"test.example.org"]
                    if self.tls and not secure:
                        caps.append(b"STARTTLS")
                    if self.auth and secure:
                        caps.append(b"AUTH " + self.auth_mechanism.encode("ascii"))
                    if self.utf8:
                        caps.append(b"SMTPUTF8")
                        if self.eightbit:
                            caps.append(b"8BITMIME")
                    if self.mixed_case_extensions:
                        # Keep greeting and extension parameters intact.
                        names = {b"STARTTLS": b"startTls", b"AUTH": b"aUtH",
                                 b"SMTPUTF8": b"smtpUtf8", b"8BITMIME": b"8bitMime"}
                        for i, cap in enumerate(caps[1:], 1):
                            keyword, sep, params = cap.partition(b" ")
                            caps[i] = names.get(keyword, keyword) + sep + params
                    conn.sendall(b"".join(b"250-" + c + b"\r\n" for c in caps[:-1]) + b"250 " + caps[-1] + b"\r\n")
                elif upper.startswith(b"HELO"):
                    conn.sendall(self.helo_reply)
                elif upper == b"STARTTLS\r\n":
                    conn.sendall(self.starttls_reply)
                    if not self.starttls_reply.startswith(b"220"):
                        continue
                    stream.close()
                    conn = self.tls.wrap_socket(conn, server_side=True)
                    stream = conn.makefile("rb")
                    secure = True
                elif upper == b"AUTH " + self.auth_mechanism.encode("ascii") + b"\r\n":
                    challenge = b"<1234.5678@example.org>"
                    default_challenge = {
                        "PLAIN": b"334 \r\n",
                        "LOGIN": b"334 VXNlcm5hbWU6\r\n",
                        "CRAM-MD5": b"334 " + base64.b64encode(challenge) + b"\r\n",
                    }[self.auth_mechanism]
                    prompt = self.auth_challenge if self.auth_challenge is not None else default_challenge
                    conn.sendall(prompt)
                    credential = stream.readline()
                    if not credential:
                        break
                    self.commands.append(credential)
                    if credential == b"*\r\n":
                        conn.sendall(b"501 cancelled\r\n")
                        continue
                    if self.auth_mechanism == "LOGIN":
                        username_ok = credential == base64.b64encode(b"test-user") + b"\r\n"
                        conn.sendall(self.password_challenge)
                        credential = stream.readline()
                        if not credential:
                            break
                        self.commands.append(credential)
                        if credential == b"*\r\n":
                            conn.sendall(b"501 cancelled\r\n")
                            continue
                        accepted = username_ok and credential == base64.b64encode(b"test-password") + b"\r\n"
                    elif self.auth_mechanism == "CRAM-MD5":
                        try:
                            challenge = base64.b64decode(prompt[4:-2], validate=True)
                        except ValueError:
                            accepted = False
                        else:
                            digest = hmac.new(b"test-password", challenge, hashlib.md5).hexdigest().encode("ascii")
                            accepted = credential == base64.b64encode(b"test-user " + digest) + b"\r\n"
                    else:
                        accepted = credential == base64.b64encode(b"\0test-user\0test-password") + b"\r\n"
                    conn.sendall(b"235 authenticated\r\n" if self.auth_ok and accepted else b"535 rejected\r\n")
                elif upper.startswith(b"MAIL FROM:"):
                    reply = self.replies.get("mail", b"250 sender ok\r\n")
                    if reply is None:
                        break
                    conn.sendall(reply)
                    if reply.startswith(b"421") and not self.hold_421:
                        break
                elif upper.startswith(b"RCPT TO:"):
                    address = line.split(b"<", 1)[1].split(b">", 1)[0].decode()
                    reply = self.replies.get(address, b"250 recipient ok\r\n")
                    if reply is None:
                        break
                    conn.sendall(reply)
                    if reply.startswith(b"421") and not self.hold_421:
                        break
                elif upper == b"DATA\r\n":
                    if self.data_reply is None:
                        break
                    conn.sendall(self.data_reply)
                    if not self.data_reply.endswith(b"\r\n"):
                        break
                    if not self.data_reply.startswith(b"354"):
                        continue
                    chunks = []
                    completed = False
                    while True:
                        part = stream.readline()
                        if not part:
                            break
                        if part == b".\r\n":
                            completed = True
                            break
                        chunks.append(part[1:] if part.startswith(b"..") else part)
                    self.wire = b"".join(chunks)
                    # A disconnected or interrupted body is not a submitted mail.
                    if not completed or self.final is None:
                        break
                    conn.sendall(self.final)
                    if not self.final.endswith(b"\r\n"):
                        break
                elif upper == b"QUIT\r\n":
                    if self.quit_reply is not None:
                        conn.sendall(self.quit_reply)
                    break
                else:
                    conn.sendall(b"500 unexpected\r\n")
            stream.close()
        except (ssl.SSLError, ConnectionResetError, ConnectionAbortedError, BrokenPipeError):
            # Expected on negative TLS/early-close tests.
            pass
        except Exception as exc:
            self.errors.append(exc)
        finally:
            if conn is not None:
                conn.close()
            if self.owns_listener:
                self.sock.close()

    def run(self, **kwargs):
        self.start(kwargs.get("host", "127.0.0.1"))
        proc = subprocess.run(
            ["php", str(ROOT / "tests/probe.php")],
            input=json.dumps({"port": self.port, **kwargs}),
            text=True, capture_output=True, cwd=ROOT, timeout=20, check=True,
        )
        self.thread.join(7)
        if self.thread.is_alive() or self.errors:
            raise AssertionError(f"SMTP fixture failed: {self.errors}")
        if proc.stderr:
            raise AssertionError(proc.stderr)
        return json.loads(proc.stdout)


class Integration(unittest.TestCase):
    def outcomes(self, result):
        self.assertIsInstance(result, dict)
        self.assertEqual(set(result), {"outcomes", "transportId"}, result)
        self.assertIsInstance(result["outcomes"], dict)
        self.assertTrue(result["outcomes"], "Submission must have recipient outcomes")
        self.assertTrue(all(status in {"accepted", "temporary_failure", "permanent_failure", "unknown"}
                            for status in result["outcomes"].values()))
        return result["outcomes"]

    def transport_id(self, result):
        self.outcomes(result)
        value = result["transportId"]
        self.assertTrue(value is None or isinstance(value, str))
        return value

    def exception_name(self, result):
        self.assertIsInstance(result, dict)
        self.assertEqual(set(result), {"exception", "message"}, result)
        self.assertIsInstance(result["exception"], str)
        self.assertIsInstance(result["message"], str)
        return result["exception"]

    def addresses(self, message, name):
        header = message[name]
        self.assertIsNotNone(header, f"Missing {name} header")
        self.assertTrue(hasattr(header, "addresses"), f"Invalid {name} header")
        self.assertTrue(header.addresses, f"Empty {name} address list")
        return header.addresses

    def part_of_type(self, parts, media_type):
        part = next((p for p in parts if p.get_content_type() == media_type), None)
        self.assertIsNotNone(part, f"Missing MIME part {media_type}")
        return part

    def test_success_mime_bcc_and_duplicate_binary_attachments(self):
        server = Server()
        result = server.run()
        self.assertEqual(self.outcomes(result), dict.fromkeys(["to@example.org", "cc@example.org", "hidden@example.org"], "accepted"))
        self.assertEqual(self.transport_id(result), "TEST123")
        self.assertIn(b"MAIL FROM:<sender@example.org>\r\n", server.commands)
        self.assertIn(b"RCPT TO:<hidden@example.org>\r\n", server.commands)
        msg = email.message_from_bytes(server.wire, policy=email.policy.default)
        self.assertEqual(msg["Subject"], "Привет")
        self.assertEqual(self.addresses(msg, "Sender")[0].addr_spec, "sender@example.org")
        self.assertEqual(self.addresses(msg, "From")[0].display_name, "Å, B")
        self.assertEqual(self.addresses(msg, "Reply-To")[0].addr_spec, "reply@example.org")
        self.assertIsNone(msg["Bcc"])
        self.assertNotIn(b"hidden@example.org", server.wire)
        self.assertEqual(msg["X-Trace"], "test")
        self.assertEqual(msg["List-Unsubscribe"], "<mailto:unsubscribe@example.org>")
        parts = list(msg.walk())
        plain = self.part_of_type(parts, "text/plain")
        html = self.part_of_type(parts, "text/html")
        self.assertEqual(plain.get_payload(decode=True), b"hello\r\n.world")
        self.assertIn(b"cid:image@example.org", html.get_payload(decode=True))
        attachments = [p for p in parts if p.get_content_disposition() == "attachment"]
        self.assertEqual(len(attachments), 2)
        for part in attachments:
            self.assertEqual(part.get_filename(), "résumé-" + "é" * 35 + ".bin")
            self.assertEqual(part.get_payload(decode=True), b"\0\xffABC")
        inline = next((p for p in parts if p.get_content_disposition() == "inline"), None)
        self.assertIsNotNone(inline)
        self.assertEqual(inline["Content-ID"], "<image@example.org>")
        self.assertEqual(inline.get_payload(decode=True), b"\x89PNG")

    def test_long_unicode_and_ascii_headers_round_trip(self):
        name = "Ж" * 95 + ' "Name", ' + "X" * 80
        subject = " " + "ASCII " * 180 + "=?UTF-8?B?dGVzdA==?= "
        s = Server()
        self.assertEqual(set(self.outcomes(s.run(name=name, subject=subject)).values()), {"accepted"})
        msg = email.message_from_bytes(s.wire, policy=email.policy.default)
        # Python's structured address parser inserts spaces between adjacent
        # encoded words in a phrase. RFC 2047 §6.2 says that this whitespace
        # is ignored. Decode the original phrase with the independent
        # RFC 2047 decoder and check the parsed mailbox separately.
        from_value = next((value for key, value in msg.raw_items() if key.lower() == "from"), None)
        self.assertIsNotNone(from_value)
        self.assertIn("<", from_value)
        phrase, mailbox = from_value.rsplit("<", 1)
        self.assertEqual(mailbox.strip(), "from@example.org>")
        decoded = str(email.header.make_header(email.header.decode_header(phrase.strip())))
        self.assertEqual(decoded, name)
        self.assertEqual(self.addresses(msg, "From")[0].addr_spec, "from@example.org")
        self.assertEqual(str(msg["Subject"]), subject)
        for line in s.wire.split(b"\r\n\r\n", 1)[0].split(b"\r\n"):
            if b"=?UTF-8?B?" in line:
                self.assertLessEqual(len(line), 76)

    def test_case_distinct_recipient_local_parts(self):
        s = Server()
        outcomes = self.outcomes(s.run(case_distinct=True))
        self.assertEqual(outcomes.get("User@example.org"), "accepted")
        self.assertEqual(outcomes.get("user@example.org"), "accepted")
        self.assertIn(b"RCPT TO:<User@example.org>\r\n", s.commands)
        self.assertIn(b"RCPT TO:<user@example.org>\r\n", s.commands)
        msg = email.message_from_bytes(s.wire, policy=email.policy.default)
        self.assertEqual([a.addr_spec for a in self.addresses(msg, "To")], ["User@example.org", "user@example.org"])

    def test_known_data_acceptance_survives_quit_failure_and_bad_transaction_id(self):
        for reply in [None, b"500 failed\r\n", b"221"]:
            with self.subTest(reply=reply):
                s = Server(quit_reply=reply)
                result = s.run()
                self.assertEqual(set(self.outcomes(result).values()), {"accepted"})
                self.assertEqual(self.transport_id(result), "TEST123")
        for final in [b"250 OK id=invalid id\r\n", b"250 OK id=" + b"x" * 257 + b"\r\n", b"250 accepted\r\n"]:
            s = Server(final=final)
            result = s.run()
            self.assertEqual(set(self.outcomes(result).values()), {"accepted"})
            self.assertIsNone(self.transport_id(result))

    def test_forwarded_recipient_and_prior_rejection_on_session_shutdown(self):
        s = Server(replies={"to@example.org": b"251 forwarding\r\n"})
        self.assertEqual(set(self.outcomes(s.run()).values()), {"accepted"})
        s = Server(replies={"to@example.org": b"550 denied\r\n", "cc@example.org": b"421 closing\r\n"})
        result = s.run()
        self.assertEqual(self.outcomes(result), {"to@example.org": "permanent_failure", "cc@example.org": "temporary_failure", "hidden@example.org": "temporary_failure"})
        self.assertNotIn(b"DATA\r\n", s.commands)

    def test_legacy_rcpt_552_is_retryable_but_other_552_replies_are_permanent(self):
        server = Server(replies={
            "to@example.org": b"552 Too many recipients\r\n",
            "cc@example.org": b"553 Mailbox not allowed\r\n",
        })
        result = server.run()
        self.assertEqual(self.outcomes(result), {
            "to@example.org": "temporary_failure",
            "cc@example.org": "permanent_failure",
            "hidden@example.org": "accepted",
        })
        self.assertEqual(server.commands.count(b"DATA\r\n"), 1)
        for kwargs in [
            {"replies": {"mail": b"552 Storage allocation exceeded\r\n"}},
            {"data_reply": b"552 Too much mail data\r\n"},
            {"final": b"552 Too much mail data\r\n"},
        ]:
            with self.subTest(kwargs=kwargs):
                server = Server(**kwargs)
                self.assertEqual(self.outcomes(server.run()), dict.fromkeys(
                    ["to@example.org", "cc@example.org", "hidden@example.org"], "permanent_failure"))

    def test_buffered_unsolicited_replies_do_not_authorize_later_commands(self):
        for options, commands in [
            ({"greeting": b"220 test.example.org ESMTP\r\n250 unsolicited\r\n"}, []),
            ({"ehlo_reply": b"250 test.example.org\r\n250 unsolicited\r\n"},
             [b"EHLO test.example.org\r\n"]),
            ({"replies": {"mail": b"250 sender ok\r\n250 unsolicited\r\n"}},
             [b"EHLO test.example.org\r\n", b"MAIL FROM:<sender@example.org>\r\n"]),
        ]:
            with self.subTest(options=options):
                server = Server(**options)
                self.assertTrue(self.exception_name(server.run()).endswith("TransportException"))
                self.assertEqual(server.commands, commands)
                self.assertEqual(server.wire, b"")

        server = Server(replies={"to@example.org": b"550 denied\r\n250 unsolicited\r\n"})
        self.assertEqual(self.outcomes(server.run()), {
            "to@example.org": "permanent_failure",
            "cc@example.org": "temporary_failure",
            "hidden@example.org": "temporary_failure",
        })
        self.assertNotIn(b"DATA\r\n", server.commands)
        self.assertNotIn(b"QUIT\r\n", server.commands)
        self.assertEqual(server.wire, b"")

        server = Server(data_reply=b"354 go\r\n250 unsolicited acceptance\r\n")
        self.assertEqual(set(self.outcomes(server.run()).values()), {"temporary_failure"})
        self.assertIn(b"DATA\r\n", server.commands)
        self.assertNotIn(b"QUIT\r\n", server.commands)
        self.assertEqual(server.wire, b"")

    def test_async_shutdown_does_not_erase_authoritative_final_acceptance(self):
        server = Server(final=b"250 2.0.0 Ok: queued as TEST123\r\n421 closing\r\n")
        result = server.run()
        self.assertEqual(set(self.outcomes(result).values()), {"accepted"})
        self.assertEqual(self.transport_id(result), "TEST123")
        self.assertNotIn(b"QUIT\r\n", server.commands)
        self.assertTrue(server.wire)

    def test_partial_recipients(self):
        s = Server(replies={"cc@example.org": b"450 later\r\n", "hidden@example.org": b"550 denied\r\n"})
        self.assertEqual(self.outcomes(s.run()), {"to@example.org": "accepted", "cc@example.org": "temporary_failure", "hidden@example.org": "permanent_failure"})
        self.assertIn(b"DATA\r\n", s.commands)

    def test_all_rejected_does_not_send_data(self):
        s = Server(replies={a: b"550 denied\r\n" for a in ["to@example.org", "cc@example.org", "hidden@example.org"]})
        self.assertEqual(set(self.outcomes(s.run()).values()), {"permanent_failure"})
        self.assertNotIn(b"DATA\r\n", s.commands)

    def test_mail_from_and_data_rejections(self):
        for kw, status in [
            ({"replies": {"mail": b"550 denied\r\n"}}, "permanent_failure"),
            ({"data_reply": b"451 later\r\n"}, "temporary_failure"),
            ({"final": b"554 denied\r\n"}, "permanent_failure"),
            ({"final": b"451 later\r\n"}, "temporary_failure"),
        ]:
            with self.subTest(kw=kw):
                s = Server(**kw)
                self.assertEqual(set(self.outcomes(s.run()).values()), {status})

    def test_lost_or_truncated_final_reply_is_unknown_only_for_pending_recipients(self):
        for final in [None, b"250", b"250 OK", b"250-queued\r\n"]:
            with self.subTest(final=final):
                s = Server(replies={"hidden@example.org": b"550 denied\r\n"}, final=final)
                self.assertEqual(self.outcomes(s.run()), {"to@example.org": "unknown", "cc@example.org": "unknown", "hidden@example.org": "permanent_failure"})

    def test_disconnect_before_data_is_safe_to_retry(self):
        for reply in [None, b"421 closing\r\n"]:
            s = Server(replies={"cc@example.org": reply})
            self.assertEqual(set(self.outcomes(s.run()).values()), {"temporary_failure"})
            self.assertNotIn(b"DATA\r\n", s.commands)

    def test_disconnect_or_truncated_reply_before_data_body_is_safe_to_retry(self):
        for reply in [None, b"354", b"354 incomplete", b"354-continued\r\n", b"250 unexpected\r\n"]:
            with self.subTest(reply=reply):
                s = Server(replies={"hidden@example.org": b"550 denied\r\n"}, data_reply=reply)
                self.assertEqual(self.outcomes(s.run()), {"to@example.org": "temporary_failure", "cc@example.org": "temporary_failure", "hidden@example.org": "permanent_failure"})
                self.assertEqual(s.wire, b"")

    def test_ehlo_fallback_only_for_complete_command_rejection(self):
        s = Server(ehlo_reply=b"502 command not implemented\r\n")
        self.assertEqual(set(self.outcomes(s.run()).values()), {"accepted"})
        self.assertIn(b"HELO test.example.org\r\n", s.commands)
        for reply in [b"450 try later\r\n", b"250", b"250-continued\r\n", b"500 broken\n"]:
            with self.subTest(reply=reply):
                s = Server(ehlo_reply=reply)
                self.assertTrue(self.exception_name(s.run()).endswith("TransportException"))
                self.assertFalse(any(c.startswith(b"HELO ") or c.startswith(b"MAIL FROM") for c in s.commands))

    def test_oversized_final_reply_is_not_acceptance(self):
        s = Server(final=b"250 " + b"x" * 507 + b"\r\n")
        self.assertEqual(self.outcomes(s.run()), dict.fromkeys(
            ["to@example.org", "cc@example.org", "hidden@example.org"], "unknown"))
        self.assertNotIn(b"QUIT\r\n", s.commands)

    def test_excessive_multiline_reply_aborts_without_fallback_or_mail(self):
        s = Server(ehlo_reply=b"250-feature\r\n" * 128 + b"250 last\r\n")
        result = s.run()
        self.assertTrue(self.exception_name(result).endswith("TransportException"))
        self.assertFalse(any(c.startswith((b"HELO ", b"MAIL FROM:")) for c in s.commands))

    def test_explicit_envelope_with_empty_reverse_path(self):
        s = Server()
        self.assertEqual(self.outcomes(s.run(override=True)), {"override@example.org": "accepted"})
        self.assertIn(b"MAIL FROM:<>\r\n", s.commands)
        self.assertIn(b"RCPT TO:<override@example.org>\r\n", s.commands)
        self.assertNotIn(b"RCPT TO:<to@example.org>\r\n", s.commands)
        msg = email.message_from_bytes(s.wire, policy=email.policy.default)
        self.assertEqual(self.addresses(msg, "To")[0].addr_spec, "to@example.org")

    def test_smtputf8_capability(self):
        s = Server(utf8=False)
        self.assertTrue(self.exception_name(s.run(utf8=True)).endswith("UnsupportedFeatureException"))
        self.assertFalse(any(c.startswith(b"MAIL FROM") for c in s.commands))
        s = Server(utf8=True, eightbit=False)
        self.assertTrue(self.exception_name(s.run(utf8=True)).endswith("UnsupportedFeatureException"))
        self.assertFalse(any(c.startswith(b"MAIL FROM") for c in s.commands))
        s = Server(utf8=True)
        self.assertEqual(self.outcomes(s.run(utf8=True, override=True)), {"ü@example.org": "accepted"})
        self.assertIn(b"MAIL FROM:<> SMTPUTF8 BODY=8BITMIME\r\n", s.commands)
        self.assertIn("RCPT TO:<ü@example.org>\r\n".encode(), s.commands)
        self.assertIn("<é@example.org>".encode("utf-8"), s.wire)
        msg = email.message_from_string(s.wire.decode("utf-8"), policy=email.policy.SMTPUTF8)
        self.assertEqual(self.addresses(msg, "From")[0].addr_spec, "é@example.org")
        self.assertEqual(self.addresses(msg, "From")[0].display_name, "Å, B")

    def test_excluded_international_blind_recipient_does_not_force_smtputf8(self):
        s = Server(utf8=False)
        self.assertEqual(self.outcomes(s.run(override=True, utf8_bcc=True)), {"override@example.org": "accepted"})
        self.assertIn(b"MAIL FROM:<>\r\n", s.commands)
        self.assertNotIn("é-hidden@example.org".encode("utf-8"), s.wire)
        self.assertFalse(any(b"SMTPUTF8" in c for c in s.commands))
        s = Server(utf8=False)
        self.assertTrue(self.exception_name(s.run(utf8_bcc=True)).endswith("UnsupportedFeatureException"))
        self.assertFalse(any(c.startswith(b"MAIL FROM") for c in s.commands))

    def test_starttls_never_downgrades(self):
        s = Server()
        result = s.run(encryption="starttls")
        self.assertTrue(self.exception_name(result).endswith("TransportException"))
        self.assertFalse(any(c.startswith(b"MAIL FROM") or c.startswith(b"AUTH") for c in s.commands))

    def test_auth_challenges_are_checked_at_every_exchange_step(self):
        with tempfile.TemporaryDirectory() as directory:
            key = str(pathlib.Path(directory) / "key.pem")
            cert = str(pathlib.Path(directory) / "cert.pem")
            subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                            "-keyout", key, "-out", cert, "-subj", "/CN=localhost",
                            "-addext", "subjectAltName=DNS:localhost"], check=True, capture_output=True)
            context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
            context.load_cert_chain(cert, key)
            for options, auth_commands in [
                ({"auth_mechanism": "CRAM-MD5", "auth_challenge": b"334 YQ==!\r\n"},
                 [b"AUTH CRAM-MD5\r\n", b"*\r\n"]),
                ({"auth_mechanism": "LOGIN", "password_challenge": b"334 Y Q==\r\n"},
                 [b"AUTH LOGIN\r\n", base64.b64encode(b"test-user") + b"\r\n", b"*\r\n"]),
            ]:
                with self.subTest(options=options):
                    server = Server(tls=context, auth=True, **options)
                    result = server.run(encryption="starttls", host="localhost", ca=cert, auth=True)
                    self.assertTrue(self.exception_name(result).endswith("TransportException"))
                    self.assertEqual(server.commands, [
                        b"EHLO test.example.org\r\n", b"STARTTLS\r\n",
                        b"EHLO test.example.org\r\n", *auth_commands,
                    ])
                    self.assertEqual(server.wire, b"")

    def test_long_cram_md5_challenge_is_supported_only_during_auth(self):
        with tempfile.TemporaryDirectory() as directory:
            key = str(pathlib.Path(directory) / "key.pem")
            cert = str(pathlib.Path(directory) / "cert.pem")
            subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                            "-keyout", key, "-out", cert, "-subj", "/CN=localhost",
                            "-addext", "subjectAltName=DNS:localhost"], check=True, capture_output=True)
            context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
            context.load_cert_chain(cert, key)
            challenge = b"<" + b"x" * 1000 + b"@example.org>"
            server = Server(tls=context, auth=True, auth_mechanism="CRAM-MD5",
                            auth_challenge=b"334 " + base64.b64encode(challenge) + b"\r\n")
            result = server.run(encryption="starttls", host="localhost", ca=cert, auth=True)
            self.assertEqual(set(self.outcomes(result).values()), {"accepted"})
            self.assertIn(b"AUTH CRAM-MD5\r\n", server.commands)
            self.assertIn(b"DATA\r\n", server.commands)

    def test_multiline_helo_never_advertises_smtp_extensions(self):
        server = Server(ehlo_reply=b"502 unsupported\r\n",
                        helo_reply=b"250-test.example.org\r\n250-SMTPUTF8\r\n250 8BITMIME\r\n")
        result = server.run(utf8=True)
        self.assertTrue(self.exception_name(result).endswith("UnsupportedFeatureException"))
        self.assertEqual(server.commands, [
            b"EHLO test.example.org\r\n", b"HELO test.example.org\r\n",
        ])
        self.assertEqual(server.wire, b"")

        server = Server(ehlo_reply=b"502 unsupported\r\n",
                        helo_reply=b"250-test.example.org\r\n250 STARTTLS\r\n",
                        starttls_reply=b"454 unavailable\r\n")
        result = server.run(encryption="starttls")
        self.assertTrue(self.exception_name(result).endswith("TransportException"))
        self.assertEqual(server.commands, [
            b"EHLO test.example.org\r\n", b"HELO test.example.org\r\n",
        ])

        server = Server(ehlo_reply=b"502 unsupported\r\n",
                        helo_reply=b"250-test.example.org\r\n250 additional greeting text\r\n")
        self.assertEqual(set(self.outcomes(server.run()).values()), {"accepted"})

    def test_mixed_case_ehlo_extensions_and_auth_after_helo(self):
        with tempfile.TemporaryDirectory() as directory:
            key = str(pathlib.Path(directory) / "key.pem")
            cert = str(pathlib.Path(directory) / "cert.pem")
            subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                            "-keyout", key, "-out", cert, "-subj", "/CN=localhost",
                            "-addext", "subjectAltName=DNS:localhost"], check=True, capture_output=True)
            context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
            context.load_cert_chain(cert, key)
            server = Server(tls=context, auth=True, utf8=True, mixed_case_extensions=True)
            result = server.run(encryption="starttls", host="localhost", ca=cert, auth=True, utf8=True)
            self.assertEqual(set(self.outcomes(result).values()), {"accepted"})
            self.assertIn(b"AUTH PLAIN\r\n", server.commands)
            self.assertTrue(any(c.startswith(b"MAIL FROM:") and b"SMTPUTF8 BODY=8BITMIME" in c for c in server.commands))
            for options, mode, prefix in [
                ({"implicit": True, "ehlo_reply": b"502 unsupported\r\n"}, "implicit", []),
                ({"posttls_ehlo_reply": b"502 unsupported\r\n"}, "starttls",
                 [b"EHLO test.example.org\r\n", b"STARTTLS\r\n"]),
            ]:
                with self.subTest(mode=mode):
                    server = Server(tls=context, auth=True, **options)
                    result = server.run(encryption=mode, host="localhost", ca=cert, auth=True)
                    self.assertTrue(self.exception_name(result).endswith("TransportException"))
                    self.assertEqual(server.commands, [
                        *prefix, b"EHLO test.example.org\r\n", b"HELO test.example.org\r\n",
                    ])
                    self.assertEqual(server.wire, b"")

    def test_tls_authentication_and_certificate_validation(self):
        with tempfile.TemporaryDirectory() as directory:
            key = str(pathlib.Path(directory) / "key.pem")
            cert = str(pathlib.Path(directory) / "cert.pem")
            subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                            "-keyout", key, "-out", cert, "-subj", "/CN=localhost",
                            "-addext", "subjectAltName=DNS:localhost"], check=True, capture_output=True)
            context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
            context.load_cert_chain(cert, key)
            for implicit in [False, True]:
                with self.subTest(implicit=implicit):
                    s = Server(tls=context, implicit=implicit, auth=True)
                    mode = "implicit" if implicit else "starttls"
                    result = s.run(encryption=mode, host="localhost", ca=cert, auth=True)
                    self.assertEqual(set(self.outcomes(result).values()), {"accepted"})
                    self.assertIn(b"AUTH PLAIN\r\n", s.commands)
                    if not implicit:
                        self.assertLess(s.commands.index(b"STARTTLS\r\n"), s.commands.index(b"AUTH PLAIN\r\n"))
            s = Server(tls=context, auth=True, auth_ok=False)
            result = s.run(encryption="starttls", host="localhost", ca=cert, auth=True)
            self.assertTrue(self.exception_name(result).endswith("TransportException"))
            self.assertIn(b"AUTH PLAIN\r\n", s.commands)
            self.assertFalse(any(c.startswith(b"MAIL FROM") for c in s.commands))
            for host, ca in [("localhost", None), ("127.0.0.1", cert)]:
                with self.subTest(host=host, ca=ca):
                    s = Server(tls=context, auth=True)
                    result = s.run(encryption="starttls", host=host, ca=ca, auth=True)
                    self.assertTrue(self.exception_name(result).endswith("TransportException"))
                    self.assertNotIn(b"AUTH PLAIN\r\n", s.commands)
                    self.assertFalse(any(c.startswith(b"MAIL FROM") for c in s.commands))


if __name__ == "__main__":
    unittest.main(verbosity=2)
