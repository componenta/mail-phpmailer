"""Independent MIME decoder for messages produced in the Pest process."""
import base64
import email
import email.policy
import json
import sys

message = email.message_from_bytes(sys.stdin.buffer.read(), policy=email.policy.default)
parts = []
defects = []
related = []

def parameter(part, header_name, name):
    # The legacy Message.get_filename/get_param convenience methods can
    # strip whitespace or unquote already-decoded headerregistry parameters.
    # Inspect the exact parsed MIME parameter instead.
    header = part[header_name]
    return None if header is None else header.params.get(name)


def tree(part):
    return [part.get_content_type(), [tree(p) for p in part.iter_parts()]] if part.is_multipart() else part.get_content_type()

for part in message.walk():
    if part.get_content_type() == "multipart/related":
        children = list(part.iter_parts())
        related.append({
            "declared_type": part.get_param("type"),
            "root_type": children[0].get_content_type() if children else None,
            "start": part.get_param("start"),
        })
    if not part.is_multipart():
        payload = part.get_payload(decode=True)
        if payload is None:
            raise ValueError("MIME leaf did not decode to bytes")
        parts.append({
            "type": part.get_content_type(),
            "disposition": part.get_content_disposition(),
            "filename": parameter(part, "Content-Disposition", "filename"),
            "name": parameter(part, "Content-Type", "name"),
            "cid": part["Content-ID"],
            "content": base64.b64encode(payload).decode("ascii"),
        })
    # Decoding can add base64 defects; collect after get_payload().
    defects.extend(str(d) or type(d).__name__ for d in part.defects)
    for field in ["Content-Type", "Content-Disposition", "Content-ID"]:
        header = part[field]
        if header is not None:
            defects.extend(str(d) or type(d).__name__ for d in getattr(header, "defects", ()))
headers = {name.lower(): str(value) for name, value in message.items()}
addresses = {name.lower(): [[a.addr_spec, a.display_name] for a in value.addresses]
             for name, value in message.items() if hasattr(value, "addresses")}
print(json.dumps({"parts": parts, "headers": headers, "defects": defects, "tree": tree(message), "addresses": addresses, "related": related}))
