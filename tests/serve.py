"""Run the same real SMTP server fixture for in-process PHP/Pest tests."""
import base64
import json
import pathlib
import ssl
import subprocess
import sys
import tempfile

from integration import Server


def main():
    options = json.loads(sys.argv[1])
    with tempfile.TemporaryDirectory(prefix="mail-pest-tls-") as directory:
        cert = None
        tls_version = options.pop("tls_version", None)
        if options.pop("tls", False):
            key = str(pathlib.Path(directory) / "key.pem")
            cert = str(pathlib.Path(directory) / "cert.pem")
            subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                            "-keyout", key, "-out", cert, "-subj", "/CN=localhost",
                            "-addext", "subjectAltName=DNS:localhost"], check=True, capture_output=True)
            context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
            context.load_cert_chain(cert, key)
            if tls_version is not None:
                version = {"1.2": ssl.TLSVersion.TLSv1_2, "1.3": ssl.TLSVersion.TLSv1_3}[tls_version]
                context.minimum_version = version
                context.maximum_version = version
            options["tls"] = context

        for name in ["final", "data_reply", "greeting", "ehlo_reply", "quit_reply", "starttls_reply", "auth_challenge", "password_challenge", "posttls_ehlo_reply", "helo_reply"]:
            if isinstance(options.get(name), str):
                options[name] = options[name].encode("utf-8")
        if "replies" in options:
            options["replies"] = {key: value.encode("utf-8") if value is not None else None for key, value in options["replies"].items()}

        server = Server(**options)
        server.sock.settimeout(2)
        print(json.dumps({"port": server.port, "ca": cert}), flush=True)
        server.thread.start()
        server.thread.join(8)
        if server.thread.is_alive():
            raise RuntimeError("SMTP server failed to stop")
        # A preconnection rejection legitimately leaves the listener unused.
        errors = [str(e) for e in server.errors if not (isinstance(e, TimeoutError) and not server.commands)]
        print(json.dumps({"commands": [c.decode("utf-8", "replace") for c in server.commands],
                          "wire": base64.b64encode(server.wire).decode("ascii"), "errors": errors}), flush=True)


if __name__ == "__main__":
    main()
