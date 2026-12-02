"""Receive inbound QR jobs and submit them to an OS printer queue."""
import argparse
import hmac
import json
import os
import re
import sqlite3
import subprocess
import tempfile
from contextlib import closing
from hashlib import sha256
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from uuid import UUID

import qrcode
from reportlab.lib.pagesizes import A4
from reportlab.lib.units import mm
from reportlab.pdfbase.pdfmetrics import stringWidth
from reportlab.pdfgen.canvas import Canvas

LAYOUTS = {(2, 3), (3, 5), (4, 6)}
SAFE_CODE = re.compile(r"[A-Za-z0-9._:/-]{1,100}")


def parse_job(body, printers):
    """Validate the wire contract before generating any print output."""
    job = str(UUID(body["job_id"]))
    queue = printers[body["printer_code"]]
    label = body["label"]
    columns, rows = label["columns"], label["rows"]
    if body["label_size"] != "A4" or label["template"] != "INBOUND_QR_A4":
        raise ValueError("Unsupported template")
    if (columns, rows) not in LAYOUTS:
        raise ValueError("Unsupported layout")
    pages = label["pages"]
    if not isinstance(pages, list) or not pages or len(pages) > 17:
        raise ValueError("Invalid page count")
    for index, page in enumerate(pages):
        if not isinstance(page, list) or not 1 <= len(page) <= columns * rows:
            raise ValueError("Invalid page")
        if index < len(pages) - 1 and len(page) != columns * rows:
            raise ValueError("Incomplete intermediate page")
        for item in page:
            sku = item["sku_code"]
            code = item["item_code"]
            kind = item["label_type"]
            if not SAFE_CODE.fullmatch(sku) or not SAFE_CODE.fullmatch(code):
                raise ValueError("Invalid identifier")
            if kind == "BOX":
                if not re.fullmatch(rf"BOX-{re.escape(sku)}-[0-9]{4,8}", code):
                    raise ValueError("Invalid box code")
                expected = code
            elif kind in {"PRODUCT", "COMPONENT"} and SAFE_CODE.fullmatch(item["serial"]):
                expected = f"HN1|SKU={sku}|ITEM={code}|SER={item['serial']}"
            else:
                raise ValueError("Invalid label type or serial")
            if item["payload"] != expected:
                raise ValueError("Invalid QR payload")
    if sum(map(len, pages)) > 100:
        raise ValueError("Too many labels")
    return job, queue, columns, rows, pages


def fit_text(canvas, value, center, y, width, font):
    size = 8
    if stringWidth(value, font, size) > width:
        size = 6
    if stringWidth(value, font, size) > width:
        while stringWidth(value + "...", font, size) > width:
            value = value[:-1]
        value += "..."
    canvas.setFillGray(0)
    canvas.setFont(font, size)
    canvas.drawCentredString(center, y, value)


def render_pdf(path, columns, rows, pages):
    canvas = Canvas(str(path), pagesize=A4)
    width, height = A4
    margin, gap = 8 * mm, 4 * mm
    cell_w = (width - 2 * margin - (columns - 1) * gap) / columns
    cell_h = (height - 2 * margin - (rows - 1) * gap) / rows
    qr_width = min(38 * mm, cell_w - 6 * mm, cell_h - 15 * mm)
    for page in pages:
        for index, item in enumerate(page):
            row, column = divmod(index, columns)
            x = margin + column * (cell_w + gap)
            y = height - margin - (row + 1) * cell_h - row * gap
            canvas.setStrokeGray(0.55)
            canvas.setLineWidth(0.3)
            canvas.rect(x, y, cell_w, cell_h)
            center = x + cell_w / 2
            bottom = y + (cell_h - qr_width - 9 * mm) / 2
            qr = qrcode.QRCode(error_correction=qrcode.constants.ERROR_CORRECT_M, border=4)
            qr.add_data(item["payload"])
            qr.make()
            matrix = qr.get_matrix()
            module = qr_width / len(matrix)
            qr_left = center - qr_width / 2
            qr_top = bottom + 9 * mm + qr_width
            canvas.setFillGray(0)
            path = canvas.beginPath()
            for qr_row, cells in enumerate(matrix):
                for qr_column, dark in enumerate(cells):
                    if dark:
                        path.rect(qr_left + qr_column * module, qr_top - (qr_row + 1) * module, module, module)
            canvas.drawPath(path, stroke=0, fill=1)
            fit_text(canvas, item["item_code"], center, bottom + 4.5 * mm, cell_w - 4 * mm, "Helvetica-Bold")
            fit_text(canvas, item["sku_code"], center, bottom + mm, cell_w - 4 * mm, "Helvetica")
        canvas.showPage()
    canvas.save()


def submit(queue, path, sumatra):
    if sumatra:
        command = [sumatra, "-silent", "-print-to", queue, "-print-settings", "paper=A4,noscale", str(path)]
    else:
        command = ["lp", "-d", queue, "-o", "media=A4", "-o", "print-scaling=none", str(path)]
    subprocess.run(command, check=True, timeout=15, capture_output=True)


class PrintHandler(BaseHTTPRequestHandler):
    timeout = 10

    def reply(self, status, **data):
        body = json.dumps(data).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_POST(self):
        job = None
        if self.path != "/print":
            self.reply(404)
            return
        if not hmac.compare_digest(self.headers.get("Authorization", "").encode(), self.server.authorization):
            self.reply(401)
            return
        try:
            size = int(self.headers.get("Content-Length", "0"))
            if not 1 <= size <= 131072:
                raise ValueError("Invalid request length")
            body = json.loads(self.rfile.read(size))
            job, queue, columns, rows, pages = parse_job(body, self.server.printers)
            if self.headers.get("Idempotency-Key") != job:
                raise ValueError("Invalid idempotency key")
        except (KeyError, ValueError, TypeError, AttributeError):
            self.reply(422, success=False, job_id=job)
            return

        digest = sha256(json.dumps(body["label"], sort_keys=True).encode() + queue.encode()).hexdigest()
        try:
            with closing(sqlite3.connect(self.server.state)) as db, db:
                claimed = db.execute("INSERT OR IGNORE INTO jobs VALUES (?, ?, 'PENDING')", (job, digest)).rowcount
                previous = db.execute("SELECT digest, status FROM jobs WHERE id = ?", (job,)).fetchone()
            if not claimed:
                if previous == (digest, "ACCEPTED"):
                    self.reply(200, success=True, job_id=job)
                else:
                    self.reply(409, job_id=job)
                return

            with tempfile.TemporaryDirectory() as directory:
                path = Path(directory) / "inbound-qr.pdf"
                render_pdf(path, columns, rows, pages)
                submit(queue, path, self.server.sumatra)
            with closing(sqlite3.connect(self.server.state)) as db, db:
                db.execute("UPDATE jobs SET status = 'ACCEPTED' WHERE id = ?", (job,))
        except (OSError, ValueError, sqlite3.Error, subprocess.SubprocessError) as error:
            self.log_error("Job %s could not be confirmed (%s)", job, type(error).__name__)
            self.reply(502, job_id=job)
            return

        self.reply(200, success=True, job_id=job)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--bind", default="127.0.0.1")
    parser.add_argument("--port", type=int, default=8766)
    parser.add_argument("--state", type=Path, required=True)
    parser.add_argument("--printer-map", type=Path, required=True)
    parser.add_argument("--sumatra", help="Full path to SumatraPDF.exe on Windows")
    args = parser.parse_args()
    token = os.environ.get("INBOUND_QR_AGENT_TOKEN", "")
    if len(token) < 24:
        parser.error("Set INBOUND_QR_AGENT_TOKEN to a random secret of at least 24 characters")
    printers = json.loads(args.printer_map.read_text(encoding="utf-8"))
    if not isinstance(printers, dict) or not printers or any(not isinstance(value, str) or not value.strip() or value.startswith("-") for value in printers.values()):
        parser.error("Provide a JSON object mapping WMS printer codes to local queue names")
    if os.name == "nt" and not args.sumatra:
        parser.error("Provide --sumatra on Windows")
    with closing(sqlite3.connect(args.state)) as db, db:
        db.execute("CREATE TABLE IF NOT EXISTS jobs (id TEXT PRIMARY KEY, digest TEXT NOT NULL, status TEXT NOT NULL)")
    with ThreadingHTTPServer((args.bind, args.port), PrintHandler) as server:
        server.authorization = f"Bearer {token}".encode()
        server.printers = printers
        server.state = args.state
        server.sumatra = args.sumatra
        server.serve_forever()


if __name__ == "__main__":
    main()
