#!/usr/bin/env python3
"""
eCW Progress Notes MLLP Sender (Dummy Script)

Simulates eCW sending a locked Progress Note as an ORU^R01 message
with an embedded Base64-encoded PDF via MLLP TCP.

Usage:
    # Send to OIE channel (full flow: script -> OIE -> OpenEMR):
    python3 test_ecw_pn_sender.py --host localhost --port 7059 --pubpid 1

    # Send directly to OpenEMR MLLP listener (skip OIE):
    python3 test_ecw_pn_sender.py --host localhost --port 6661 --pubpid 1 --transform

    # Custom patient details:
    python3 test_ecw_pn_sender.py --host localhost --port 7059 --pubpid 56112 \
        --name "Smith^John" --dob 19850315 --sex M
"""

import argparse
import base64
import socket
import sys
from datetime import datetime


def build_test_pdf():
    """Build a minimal valid PDF for testing."""
    pdf = (
        "%PDF-1.4\n"
        "1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n"
        "2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n"
        "3 0 obj<</Type/Page/MediaBox[0 0 612 792]/Parent 2 0 R"
        "/Resources<</Font<</F1 4 0 R>>>>/Contents 5 0 R>>endobj\n"
        "4 0 obj<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>endobj\n"
        "5 0 obj<</Length 64>>stream\n"
        "BT /F1 12 Tf 100 700 Td (eCW Progress Note - Test Document) Tj ET\n"
        "endstream\nendobj\n"
        "xref\n0 6\n"
        "trailer<</Size 6/Root 1 0 R>>\n"
        "startxref\n0\n%%EOF"
    )
    return pdf.encode("ascii")


def build_oru_message(pubpid, name, dob, sex, npi="2002001593"):
    """Build an eCW-format ORU^R01 with embedded PDF in OBX.5."""
    ts = datetime.now().strftime("%Y%m%d%H%M%S")
    ctrl_id = f"ECWPN{ts}"

    pdf_bytes = build_test_pdf()
    b64_pdf = base64.b64encode(pdf_bytes).decode("ascii")

    lastname, firstname = (name.split("^") + [""])[:2]

    segments = [
        f"MSH|^~\\&|eCW|IFDECD|OPENEMR|DE_FAC|{ts}||ORU^R01|{ctrl_id}|P|2.3",
        (
            f"PID|1|{pubpid}||{pubpid}|{lastname}^{firstname}||{dob}|{sex}"
            f"|||123 Main St^^George Town^KY^KY1-1234||555-0100||||||"
        ),
        f"PV1|1|O|||||{npi}^Provider^Test||||||||||||ENC-{ts}",
        f"ORC|RE||PN-ECW-{ts}",
        f"OBR|1||PN-ECW-{ts}|11506-3^Progress Note|||{ts}",
        f"OBX|1|ED|11506-3^Progress Note||^Application^PDF^Base64^{b64_pdf}",
    ]

    return "\r".join(segments) + "\r", ctrl_id, len(pdf_bytes), len(b64_pdf)


def transform_oru_to_mdm(oru_msg):
    """
    Simulate the CH-N OIE channel transformation: ORU^R01 -> MDM^T02.
    Used when sending directly to OpenEMR (--transform flag).
    """
    segs = oru_msg.rstrip("\r").split("\r")
    out = []
    obs_datetime = ""
    filler_order = ""

    for seg in segs:
        if not seg.strip():
            continue
        fields = seg.split("|")
        seg_type = fields[0]

        if seg_type == "MSH":
            fields[8] = "MDM^T02"
            out.append("|".join(fields))
        elif seg_type == "PID":
            # Remap PID.2 -> PID.3 for pubpid matching
            pid2 = fields[2].split("^")[0] if len(fields) > 2 else ""
            pid3 = fields[3].split("^")[0] if len(fields) > 3 else ""
            pid4 = fields[4].split("^")[0] if len(fields) > 4 else ""
            pubpid = pid2 or pid4 or pid3
            fields[3] = pubpid
            out.append("|".join(fields))
        elif seg_type == "PV1":
            out.append(seg)
        elif seg_type == "ORC":
            pass  # Skip
        elif seg_type == "OBR":
            filler_order = fields[3] if len(fields) > 3 else ""
            obs_datetime = fields[7] if len(fields) > 7 else ""
            unique_id = filler_order or f"PN-{int(datetime.now().timestamp())}"
            txa = f"TXA|1|Progress Notes||{obs_datetime}|||||||||{unique_id}|||||AU"
            out.append(txa)
        elif seg_type == "OBX":
            out.append(seg)
        else:
            out.append(seg)

    return "\r".join(out) + "\r"


def send_mllp(host, port, message, timeout=30):
    """Send an HL7 message via MLLP and return the ACK."""
    VT = b"\x0b"
    FS_CR = b"\x1c\x0d"

    framed = VT + message.encode("ascii") + FS_CR

    sock = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    sock.settimeout(timeout)

    try:
        sock.connect((host, port))
        sock.sendall(framed)
        print(f"    Sent {len(framed)} bytes")

        # Read ACK
        ack_data = b""
        while True:
            try:
                chunk = sock.recv(4096)
                if not chunk:
                    break
                ack_data += chunk
                if b"\x1c\x0d" in ack_data:
                    break
            except socket.timeout:
                break

        # Strip MLLP framing
        ack_text = ack_data.replace(b"\x0b", b"").replace(b"\x1c", b"").replace(b"\x0d", b"\n")
        return ack_text.decode("ascii", errors="replace")

    finally:
        sock.close()


def main():
    parser = argparse.ArgumentParser(
        description="Simulate eCW sending Progress Notes via MLLP"
    )
    parser.add_argument("--host", default="localhost", help="Target host (default: localhost)")
    parser.add_argument("--port", type=int, default=7059, help="Target port (default: 7059 for OIE CH-N)")
    parser.add_argument("--pubpid", default="1", help="Patient pubpid/account number (default: 1)")
    parser.add_argument("--name", default="Khan^Abraham", help="Patient name as Last^First (default: Khan^Abraham)")
    parser.add_argument("--dob", default="19021106", help="Patient DOB as YYYYMMDD (default: 19021106)")
    parser.add_argument("--sex", default="M", choices=["M", "F", "U"], help="Patient sex (default: M)")
    parser.add_argument("--transform", action="store_true",
                        help="Transform ORU->MDM locally (use when sending directly to OpenEMR, not OIE)")
    args = parser.parse_args()

    print("=" * 60)
    print("eCW Progress Notes MLLP Sender (Dummy)")
    print("=" * 60)

    # Step 1: Build ORU^R01
    print(f"\n[1] Building eCW-format ORU^R01...")
    oru_msg, ctrl_id, pdf_size, b64_len = build_oru_message(
        args.pubpid, args.name, args.dob, args.sex
    )
    print(f"    Control ID: {ctrl_id}")
    print(f"    Patient: {args.name} (pubpid: {args.pubpid})")
    print(f"    PDF size: {pdf_size} bytes, Base64: {b64_len} chars")
    print(f"    Message size: {len(oru_msg)} bytes")

    # Step 2: Optionally transform
    if args.transform:
        print(f"\n[2] Transforming ORU^R01 -> MDM^T02 (local transform mode)...")
        message = transform_oru_to_mdm(oru_msg)
        print(f"    Transformed message size: {len(message)} bytes")
    else:
        print(f"\n[2] Sending raw ORU^R01 (OIE channel will transform)...")
        message = oru_msg

    # Show segments (truncate OBX)
    print(f"\n[3] Message segments:")
    for seg in message.rstrip("\r").split("\r"):
        if seg.startswith("OBX") and len(seg) > 120:
            print(f"    {seg[:100]}...[TRUNCATED]")
        else:
            print(f"    {seg}")

    # Step 3: Send via MLLP
    print(f"\n[4] Sending via MLLP to {args.host}:{args.port}...")
    try:
        ack = send_mllp(args.host, args.port, message)
    except ConnectionRefusedError:
        print(f"    ERROR: Connection refused on {args.host}:{args.port}")
        print(f"    Make sure the target is listening.")
        sys.exit(1)
    except socket.timeout:
        print(f"    ERROR: Connection timed out")
        sys.exit(1)
    except Exception as e:
        print(f"    ERROR: {e}")
        sys.exit(1)

    # Step 4: Parse ACK
    print(f"\n[5] ACK response:")
    for line in ack.strip().split("\n"):
        if line.strip():
            print(f"    {line.strip()}")

    ack_ok = "|AA|" in ack
    print(f"\n    Status: {'AA (Accepted)' if ack_ok else 'ERROR (not AA)'}")

    # Summary
    print(f"\n{'=' * 60}")
    print(f"Summary:")
    print(f"  Target:      {args.host}:{args.port}")
    print(f"  Mode:        {'Direct (ORU->MDM transform)' if args.transform else 'Via OIE (raw ORU)'}")
    print(f"  Patient:     {args.name} (pubpid: {args.pubpid})")
    print(f"  Message:     {'MDM^T02' if args.transform else 'ORU^R01'}")
    print(f"  ACK:         {'PASS (AA)' if ack_ok else 'FAIL'}")
    print(f"{'=' * 60}")

    sys.exit(0 if ack_ok else 1)


if __name__ == "__main__":
    main()
