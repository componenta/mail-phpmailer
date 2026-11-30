# Componenta Mail PHPMailer

SMTP submission adapter for [Componenta Mail](https://github.com/componenta/mail) using PHPMailer 7.2+. PHP 8.5+, mbstring and OpenSSL required.

## Usage

```php
use Componenta\Mail\{Address, Body, Message};
use Componenta\Mail\PHPMailer\{Encryption, SmtpConfig, SmtpCredentials, SmtpMailer};

$mailer = new SmtpMailer(new SmtpConfig(
    host: 'smtp.example.org',
    encryption: Encryption::StartTls,
    port: 587,
    credentials: new SmtpCredentials($username, $password),
));
$result = $mailer->send(new Message(
    from: new Address('orders@example.org'),
    subject: 'Order confirmation',
    body: Body::html('<p>Thank you.</p>', 'Thank you.'),
    to: [new Address('customer@example.net')],
));
```

Use port 465 with Encryption::ImplicitTls. STARTTLS is mandatory by default; no silent plaintext fallback. TLS 1.2 or later is required. Peer and hostname verification cannot be disabled. A trusted local CA file may be supplied for private certificate authorities. Unencrypted SMTP requires explicit Encryption::None and cannot use credentials. Configuration is trusted application data (never accept an arbitrary SMTP host or CA file from a request). Passwords are redacted in debug output and credentials refuse serialization. PHP's exception argument settings and application logging still need appropriate production hardening.

## Semantics

- Every send creates a fresh MIME encoder and SMTP connection. No global configuration, connection reuse or retry. MIME preparation uses the core's validated address model and isolated line endings, without changing PHPMailer's process-global validator or line ending state.
- PHPMailer constructs multipart bodies, boundaries, transfer encoding, SMTP command/reply handling, dot stuffing and the underlying connection. Small internal extensions preserve explicit empty text alternatives, the Sender header, all attachments (including identical ones), and RFC 2231 filename parameters; they also reject truncated SMTP replies and incomplete writes, supply the RFC 6531 MAIL parameters and enforce TLS 1.2+.
- The effective envelope determines MAIL FROM/RCPT TO independently of visible headers. Bcc is never emitted as a header. SMTPUTF8 and 8BITMIME must be advertised if required by visible message headers or the effective envelope; MAIL FROM then includes both SMTPUTF8 and BODY=8BITMIME (RFC 6531). Unsupported message forms are rejected before DATA; Case-distinct local parts and all core-supported mailboxes are preserved. Display names and unstructured fields use bounded RFC 2047 encoded words with folding, including long ASCII and literal encoded-word syntax. Supplementary structured headers (including Keywords) must be ASCII values in their own grammar, within the SMTP line limit. Encapsulated multipart/* and message/* attachments are not supported. ASCII DNS hostnames and IPv4 are supported; use a DNS hostname for normal TLS verification. IPv6 literals, OAuth, DKIM signing, connection pooling and DSN options are not exposed in this version.
- MIME text line endings are normalized to CRLF. Bodies and attachments use base64 transfer encoding. Wire messages are checked before submission for overlong lines and Bcc leakage. Attachments are in-memory snapshots; this is not a streaming MIME writer. No automatic HTML-to-text conversion.
- RCPT acceptance is provisional until final DATA acceptance. A complete 250 DATA response means Accepted, not proof of delivery. A complete 4xx/5xx rejection means TemporaryFailure/PermanentFailure. Failure before the DATA terminator is attempted cannot complete an SMTP handoff; pending recipients may be retried. Lost or malformed final responses after the terminator is attempted are Unknown for affected recipients. An authoritative final response is retained even if subsequent processing fails. EHLO falls back to HELO only after a complete 500/502/504 reply. The adapter requires stream_socket_client to preserve TLS context options. Previously rejected recipients retain their result. If a transaction is aborted before DATA, unsubmitted recipients are safe to retry. A failure to establish the SMTP session or an unsupported message may throw a transport exception before handoff. Do not automatically retry Unknown or Accepted. Cleanup never changes a submission result. The transport ID is optional and is not an idempotency key.
- Protocol transcripts and raw SMTP errors are not exposed by this adapter; server responses and message contents can contain sensitive data.

## Development

The core package is currently available from its Git repository (dev-main). This repository declares it explicitly for development. Before public release, publish a compatible core release and require the corresponding stable version. When consuming the development version in another project, configure the core VCS repository and allow that specific dev version in the root Composer project.

```sh
composer install
composer check
```

Pest tests cover configuration and MIME encoding. Python integration tests launch a loopback SMTP server and invoke the real adapter. They use no external SMTP service or real credentials. Certificate tests use a temporary local CA/certificate. The SMTP adapter does not implement a queue, retry policy, or DI integration.

### Quality measurements

Run `composer mutate` with Xdebug coverage enabled, and `composer bench` without Xdebug. Mutation runs include all source classes rather than only covered lines; uncovered mutations are reported. Benchmarks report the median elapsed microseconds per operation over five samples and the largest incremental PHP-managed peak allocation, not RSS or a performance guarantee. The MIME benchmark excludes network delivery; the subprocess SMTP integration suite is not instrumented by Pest's mutation engine. The in-process Pest SMTP tests execute the adapter directly and run only the loopback fixture in a subprocess, so those paths participate in Pest mutation analysis. The independent Python end-to-end suite remains a separate check.

`composer mutate:integration` runs a baseline SMTP integration suite and targeted semantic mutations in an isolated temporary copy of source, tests and dependencies. It requires every listed mutant to be detected by a real SMTP regression test; infrastructure errors and syntax failures are not counted as kills. This targeted score is distinct from the general Pest mutation score.

Pest network and MIME round-trip tests require Python 3, loopback sockets and the OpenSSL CLI in development. They use no external mail service or real credentials.

SMTP sessions close without QUIT when the command sequence can no longer be trusted; complete ordinary rejections and final acceptance allow a graceful QUIT. Replies containing prohibited control bytes are not treated as reliable submission evidence. The MIME renderer does not construct PHPMailer's transport recipient index.

SMTP writes are fail-closed on incomplete or failed writes, with scoped warning handling and no command-data logging. The test suite exercises partial and throwing PHP stream implementations deterministically in addition to real socket/TLS fixtures. The independent MIME decoder checks the entire multipart tree and both filename parameters, including long RFC 2231 continuations.

RFC 2231 filename continuations preserve whole UTF-8 characters as well as percent escapes, so each segment can be decoded by clients without assembling partial UTF-8 sequences first.

The internal `SmtpTransaction` owns the command sequence and per-recipient outcome classification for an already negotiated connection. `SmtpMailer` owns connection setup and closure. Tests inject deterministic exceptions at the internal SMTP writer boundary while all other commands and all replies use a real socket, including faults at RCPT, DATA body, and the DATA terminator. No public test-only hooks are required.

ASCII filenames containing encoded-word introducers (`=?`) use RFC 2231 parameters instead of quoted ASCII parameters, preventing legacy MIME decoders from interpreting literal filename text as RFC 2047 syntax.

After a complete rejection of the initial DATA command, the adapter restores PHPMailer's command-mode state so an orderly QUIT is possible. Ambiguous replies and 421 shutdowns still cause immediate closure without additional commands.

The mutation workflow enforces a minimum Pest score of 90% across all source classes, including uncovered mutations. The regular CI also checks production platform requirements and runs Composer's locked production dependency audit. The SMTP timeout limits connection and individual protocol operations; it is not an overall submission deadline.

Message-ID is generated afresh by PHPMailer using the validated From domain directly, including numeric or single-label domains accepted by the core. No HTTP SERVER_NAME or machine-hostname fallback is used. It is not a stable idempotency key across submissions.

The adapter opens sockets with an explicit stream context and never extends the application's `max_execution_time`. Incoming SMTP replies are limited to 512 octets per line (RFC 5321) and 128 lines per response (local resource limit). The reader applies the remaining monotonic per-response timeout before each blocking byte read, including a slow or fragmented line; it does not guarantee a global wall-clock submission deadline. Malformed, incomplete or oversized replies are not interpreted as accepted messages.

The targeted fault suite now includes both incoming reply resource boundaries. The earlier `accept_truncated_reply` mutation of the downstream confirmation check became equivalent on the real transport path after the bounded reader started rejecting malformed replies first. The truncated-reply regression tests remain; the unrestricted Pest mutation analysis still includes the downstream check.

Every multipart/related entity declares its HTML root media type as required by RFC 2387; the first part is the root when no start parameter is present.

The benchmark also measures validated SMTP reply reading over an already-connected local socket pair: a short response, an eight-line EHLO response, a 512-octet line, and a 128-line response. Each operation verifies the exact response and includes the fixture write; DNS, TLS handshakes and remote latency are excluded.

A single internal TLS policy supplies the explicit peer/hostname verification options and TLS 1.2/1.3 protocol mask to both implicit TLS and STARTTLS. STARTTLS also rejects unread plaintext buffered beyond the final 220 response; no pre-TLS response bytes may be reused after upgrading the socket. Rejection of STARTTLS is tested against the complete command transcript, not just absence of authentication.

CI additionally requires at least 90% of all generated mutations to be reported as `tested`. Timeouts, uncovered and surviving mutations remain in the denominator and cannot inflate this stricter result. The independent summary checker fails closed on malformed or missing reports.

A real multi-session regression uses the same `SmtpMailer` for an ambiguous SMTPUTF8 submission, a temporary sender refusal and a successful ordinary submission. It checks that capabilities, envelope recipients, transport identifiers, message headers and outcomes cannot leak across calls.

RFC 5321 §4.5.3.1.10 allows for legacy servers that report recipient-buffer exhaustion as RCPT reply 552 instead of 452. Because that use cannot reliably be distinguished from other RCPT 552 replies using the basic code alone, the adapter conservatively classifies RCPT 552 as TemporaryFailure. A 552 response to MAIL FROM, the initial DATA command or final DATA remains PermanentFailure. This is a recipient-specific compatibility policy, not automatic retry: the caller decides whether and when to resubmit only eligible TemporaryFailure recipients using a fresh envelope.

A configured IPv4 `helo` identity is rendered as a bracketed address literal in EHLO, including the EHLO after STARTTLS (RFC 5321 §§4.1.1.1, 4.1.3). The configured value and the legacy HELO fallback are unchanged. Configure the client's actual DNS hostname or IPv4 identity; `localhost` is a local-development default, not a suitable public Internet identity.

Password authentication supports PHPMailer's PLAIN, LOGIN and CRAM-MD5 mechanisms over verified TLS. RFC 4954 allows SASL challenges beyond the ordinary 512-octet SMTP reply limit: an expected first `334 ` line has a separate local cap of 12,288 wire octets including the prefix and CRLF. A complete invalid Base64 challenge cancels AUTH without transmitting credentials; incomplete or oversized challenges abort the connection. Other SMTP replies retain the ordinary limits. OAuth remains unsupported.

Independent SMTP fault tests exercise cancellation at both the initial SASL challenge and the LOGIN password challenge. They also verify that a valid extended CRAM-MD5 challenge succeeds; targeted mutations disable these guarantees to ensure the tests detect the behavioral regressions.

Quoted ASCII attachment parameters are checked against the actual escaped wire-line length; if the 76-octet folding budget would be exceeded, the encoder uses RFC 2231 continuations instead. This preserves literal quotation marks without relying on unusually long quoted parameter lines.

The independent MIME oracle checks decoded headerregistry parameter values directly rather than Python's legacy filename convenience accessor, which can normalize literal outer quotes or spaces after parsing. Both Content-Type `name` and Content-Disposition `filename` are verified separately.

EHLO extension keywords are normalized case-insensitively as required by RFC 5321 §4.1.1.1, without altering server greetings or extension parameters. AUTH is attempted only after successful extended SMTP negotiation, never after HELO fallback, even over verified TLS. Servers lacking a supported advertised authentication mechanism fail before MAIL FROM.

Only EHLO replies advertise ESMTP extensions. Multiline HELO greeting text is never interpreted as an extension announcement; this prevents accidental STARTTLS or SMTPUTF8 negotiation after legacy fallback. The adapter does not implement optional SIZE predeclaration: actual SMTP size refusals remain classified according to their command and reply code.

The adapter does not pipeline SMTP commands. Before issuing a command (and before sending DATA body bytes), it rejects an unsolicited second reply already present in PHP's stream read buffer. This prevents buffered responses from being attributed to a later command. It is not a guarantee of detecting all asynchronously arriving bytes; server protocol compliance is still required. An already authoritative final 250 result remains accepted if an asynchronous shutdown notice follows it. See RFC 5321 §§3.8, 4.2 and 4.3.1.

The independent fault suite counts only explicit unittest assertion failures of the selected test. Import failures, test errors, skipped tests, unexpected selection, fixture failures and timeouts cannot count as detected mutations. Response and MIME assertions check the expected shape before reading fields; the classifier is covered by its own tests.

Only connection negotiation and capability validation can translate arbitrary exceptions into a guaranteed pre-handoff TransportException. Transaction outcome classification belongs to SmtpTransaction; the outer connection owner only closes the socket and never relabels an unexpected post-handoff error as safe to retry. Tests inject failures immediately after an authoritative DATA acknowledgement and during transport identifier extraction, retaining accepted recipients and earlier rejections. An unexpected programming or process-level failure is not a retry signal.
