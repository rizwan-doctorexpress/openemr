#!/usr/bin/env python3
"""
SENAITE ORM^O01 MLLP Test Sender

Sends a sample ORM^O01 lab order message via MLLP to the
CH-OpenEMR_to_SENAITE_ORM_to_FHIR channel on port 6006.
The channel transforms it to a FHIR R5 Bundle and POSTs to SENAITE.

Usage:
    # Default: send a CBC order for Jane Doe
    python3 test_senaite_orm_sender.py

    # Custom host/port:
    python3 test_senaite_orm_sender.py --host localhost --port 6006

    # Custom patient and test:
    python3 test_senaite_orm_sender.py --pid 100 --name "Smith^John^M" \
        --dob 19850315 --sex M --test-code 58410-2 --test-name "CBC panel"

    # STAT priority:
    python3 test_senaite_orm_sender.py --priority S
"""

import argparse
import socket
import sys
from datetime import datetime

# MLLP framing
MLLP_START = b'\x0b'
MLLP_END = b'\x1c\x0d'


def build_orm_message(pid, name, dob, sex, phone, address,
                      test_code, test_name, priority, specimen,
                      dx_code, dx_desc,
                      provider_npi, provider_name,
                      send_app, send_fac, recv_app, recv_fac):
    """Build an ORM^O01 message matching OpenEMR's output format."""
    now = datetime.now().strftime('%Y%m%d%H%M%S')
    msg_ctrl = f"ORM{pid.zfill(5)}{datetime.now().strftime('%H%M%S')}"

    # Parse address
    addr_parts = address.split('^') if address else ['', '', '', '', '']
    while len(addr_parts) < 5:
        addr_parts.append('')

    # Parse name
    name_parts = name.split('^') if name else ['Doe', 'Jane', '']
    while len(name_parts) < 3:
        name_parts.append('')

    segments = [
        # MSH
        f"MSH|^~\\&|{send_app}|{send_fac}|{recv_app}|{recv_fac}|{now}||ORM^O01|{msg_ctrl}|P|2.3",
        # PID
        (f"PID|1||{pid}||{name_parts[0]}^{name_parts[1]}^{name_parts[2]}||{dob}|{sex}||"
         f"|{addr_parts[0]}^^{addr_parts[1]}^{addr_parts[2]}^{addr_parts[3]}"
         f"||{phone}"),
        # PV1 (minimal)
        f"PV1|1|O",
        # IN1 (minimal insurance)
        f"IN1|1||SELF",
        # ORC
        f"ORC|NW|{pid}-ORD-001|||||||{now}|||{provider_npi}^{provider_name}",
        # OBR
        f"OBR|1|{pid}-ORD-001||{test_code}^{test_name}^LN|{priority}||{now}|||||||{specimen}||{provider_npi}^{provider_name}",
    ]

    # DG1 (optional diagnosis)
    if dx_code:
        segments.append(
            f"DG1|1||{dx_code}^{dx_desc}^I10"
        )

    # OBX (sample clinical Q&A - not mapped to SENAITE but present in real messages)
    segments.append(
        f"OBX|1|TX|CLIN_QA^Clinical Question||Patient reports fatigue||||||F"
    )

    return '\r'.join(segments) + '\r'


def send_mllp(host, port, message):
    """Send an HL7 message via MLLP and return the response."""
    sock = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    sock.settimeout(15)

    try:
        print(f"[SENDER] Connecting to {host}:{port}...")
        sock.connect((host, port))
        print(f"[SENDER] Connected.")

        # MLLP-frame the message
        frame = MLLP_START + message.encode('utf-8') + MLLP_END
        sock.sendall(frame)
        print(f"[SENDER] Sent {len(message)} bytes (MLLP framed)")

        # Read response
        response = b''
        while True:
            try:
                data = sock.recv(4096)
                if not data:
                    break
                response += data
                if MLLP_END in response:
                    break
            except socket.timeout:
                break

        if response:
            # Strip MLLP framing
            resp_text = response.replace(MLLP_START, b'').replace(MLLP_END, b'')
            return resp_text.decode('utf-8', errors='replace')
        return None

    finally:
        sock.close()


def main():
    parser = argparse.ArgumentParser(
        description='SENAITE ORM^O01 MLLP Test Sender - sends lab orders to CH-SENAITE-ORM channel'
    )
    parser.add_argument('--host', default='localhost',
                        help='Target host (default: localhost)')
    parser.add_argument('--port', type=int, default=6006,
                        help='Target port (default: 6006 for CH-SENAITE-ORM)')
    parser.add_argument('--pid', default='42',
                        help='Patient MRN (default: 42)')
    parser.add_argument('--name', default='Doe^Jane^M',
                        help='Patient name Last^First^MI (default: Doe^Jane^M)')
    parser.add_argument('--dob', default='19670502',
                        help='Date of birth YYYYMMDD (default: 19670502)')
    parser.add_argument('--sex', default='F', choices=['M', 'F', 'U'],
                        help='Sex (default: F)')
    parser.add_argument('--phone', default='(345)555-0100',
                        help='Phone (default: (345)555-0100)')
    parser.add_argument('--address', default='123 Main St^George Town^KY^KY1-1001',
                        help='Address: Addr1^City^State^ZIP')
    parser.add_argument('--test-code', default='58410-2',
                        help='LOINC test code (default: 58410-2 CBC panel)')
    parser.add_argument('--test-name', default='CBC panel - Blood by Automated count',
                        help='Test display name')
    parser.add_argument('--priority', default='R', choices=['R', 'S', 'A'],
                        help='Priority: R=Routine, S=STAT, A=ASAP (default: R)')
    parser.add_argument('--specimen', default='BLD',
                        help='Specimen source: BLD, SER, UR, etc. (default: BLD)')
    parser.add_argument('--dx-code', default='R53.83',
                        help='ICD-10 diagnosis code (default: R53.83)')
    parser.add_argument('--dx-desc', default='Other fatigue',
                        help='Diagnosis description (default: Other fatigue)')
    parser.add_argument('--provider-npi', default='1234567890',
                        help='Ordering provider NPI (default: 1234567890)')
    parser.add_argument('--provider-name', default='Willis^Sam^M',
                        help='Provider name Last^First^MI (default: Willis^Sam^M)')
    parser.add_argument('--send-app', default='OPENEMR',
                        help='Sending Application (default: OPENEMR)')
    parser.add_argument('--send-fac', default='DOCTORS_EXPRESS',
                        help='Sending Facility (default: DOCTORS_EXPRESS)')
    parser.add_argument('--recv-app', default='SENAITE',
                        help='Receiving Application (default: SENAITE)')
    parser.add_argument('--recv-fac', default='NARALABS',
                        help='Receiving Facility (default: NARALABS)')
    args = parser.parse_args()

    msg = build_orm_message(
        pid=args.pid,
        name=args.name,
        dob=args.dob,
        sex=args.sex,
        phone=args.phone,
        address=args.address,
        test_code=args.test_code,
        test_name=args.test_name,
        priority=args.priority,
        specimen=args.specimen,
        dx_code=args.dx_code,
        dx_desc=args.dx_desc,
        provider_npi=args.provider_npi,
        provider_name=args.provider_name,
        send_app=args.send_app,
        send_fac=args.send_fac,
        recv_app=args.recv_app,
        recv_fac=args.recv_fac,
    )

    priority_label = {'R': 'Routine', 'S': 'STAT', 'A': 'ASAP'}

    print(f"\n{'='*70}")
    print(f"  SENAITE ORM^O01 MLLP Test Sender")
    print(f"{'='*70}")
    print(f"  Target    : {args.host}:{args.port}")
    print(f"  Channel   : CH-OpenEMR_to_SENAITE_ORM_to_FHIR")
    print(f"  Patient   : {args.name} (MRN={args.pid})")
    print(f"  Test      : {args.test_code} - {args.test_name}")
    print(f"  Priority  : {priority_label.get(args.priority, args.priority)}")
    print(f"  Specimen  : {args.specimen}")
    print(f"  Diagnosis : {args.dx_code} - {args.dx_desc}")
    print(f"  Provider  : {args.provider_name} (NPI: {args.provider_npi})")
    print(f"{'='*70}")
    print(f"\n[SENDER] HL7 ORM^O01 Message:")
    for seg in msg.split('\r'):
        if seg.strip():
            print(f"  {seg}")

    print()
    response = send_mllp(args.host, args.port, msg)

    if response:
        print(f"\n[SENDER] ACK Response:")
        for seg in response.split('\r'):
            if seg.strip():
                print(f"  {seg}")
        if 'AA' in response:
            print(f"\n[SENDER] Result: ACCEPTED (AA)")
            print(f"[SENDER] The ORM order was received by OIE and will be")
            print(f"         transformed to FHIR Bundle and sent to SENAITE.")
            print(f"[SENDER] Check OIE logs: docker logs oie --tail 50 | grep SENAITE-ORM")
        elif 'AE' in response:
            print(f"\n[SENDER] Result: APPLICATION ERROR (AE)")
        elif 'AR' in response:
            print(f"\n[SENDER] Result: REJECTED (AR)")
    else:
        print(f"\n[SENDER] No response received (timeout or connection closed)")

    print(f"{'='*70}\n")


if __name__ == '__main__':
    main()
