"""Generate the private portion of Connect in the build script's temporary tree."""
import os
from pathlib import Path
import sys

raw = sys.stdin.buffer.read(8193)
key = raw.removesuffix(b"\r\n") if raw.endswith(b"\r\n") else raw.removesuffix(b"\n")
if len(raw) > 8192 or not key or any(c < 33 or c > 126 for c in key):
    sys.exit("Ein einzeiliger API-Key auf stdin ist erforderlich.")

# Mask the literal so accidental text/strings scans do not print the credential.
# A distributed executable is not a secret store.
mask = os.urandom(len(key))
masked = bytes(a ^ b for a, b in zip(key, mask))
def go_bytes(data):
    return ", ".join(str(byte) for byte in data)

with Path(sys.argv[1]).open("x", encoding="ascii") as generated:
    generated.write(f"""package main
func init() {{
    productKey = func() string {{
        key := []byte{{{go_bytes(masked)}}}
        mask := []byte{{{go_bytes(mask)}}}
        for i := range key {{ key[i] ^= mask[i] }}
        return string(key)
    }}
}}
""")
