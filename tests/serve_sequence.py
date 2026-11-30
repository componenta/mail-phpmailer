"""Three successive submissions over independent connections to one port."""
import base64
import json
import socket

from integration import Server


def main():
    with socket.socket() as listener:
        listener.bind(("127.0.0.1", 0))
        listener.listen(1)
        listener.settimeout(3)
        print(json.dumps({"port": listener.getsockname()[1]}), flush=True)
        scenarios = [
            {
                "utf8": True,
                "replies": {"rejected@example.org": b"550 denied\r\n"},
                "final": None,
            },
            {"replies": {"mail": b"451 temporarily unavailable\r\n"}},
            {"final": b"250 2.0.0 Ok: queued as FRESH123\r\n"},
        ]
        reports = []
        for options in scenarios:
            server = Server(listener=listener, **options)
            server.serve()
            if server.errors:
                raise RuntimeError(f"SMTP sequence fixture failed: {server.errors}")
            reports.append({
                "commands": [command.decode("utf-8") for command in server.commands],
                "wire": base64.b64encode(server.wire).decode("ascii"),
            })
        print(json.dumps(reports), flush=True)


if __name__ == "__main__":
    main()
