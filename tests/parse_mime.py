"""Independent MIME decoder for messages produced in the Pest process."""
import base64
import email
import email.policy
import json
import sys

message = email.message_from_bytes(sys.stdin.buffer.read(), policy=email.policy.default)
parts = []
defects = []
for part in message.walk():
    defects.extend(str(d) or type(d).__name__ for d in part.defects)
    if not part.is_multipart():
        payload = part.get_payload(decode=True)
        parts.append({
            "type": part.get_content_type(),
            "disposition": part.get_content_disposition(),
            "filename": part.get_filename(),
            "cid": part["Content-ID"],
            "content": base64.b64encode(payload or b"").decode("ascii"),
        })
headers = {name.lower(): str(value) for name, value in message.items()}
print(json.dumps({"parts": parts, "headers": headers, "defects": defects}))
