"""Exercise the real HTTP and PDF paths with a disposable print queue."""
import http.client
import json
import shutil
import sqlite3
import threading
import unittest
from contextlib import closing
from http.server import ThreadingHTTPServer
from pathlib import Path
from tempfile import TemporaryDirectory
from unittest.mock import patch
from uuid import uuid4

import inbound_qr_agent as agent


class InboundQrAgentTest(unittest.TestCase):
    def test_sends_to_the_mapped_queue_exactly_once(self):
        token = "Bearer local-smoke-test-token"
        job_id = str(uuid4())
        items = []
        for index in range(7):
            sku = "DSM17-100B"
            serial = f"{12403178740 + index:012d}"
            items.append({
                "sku_code": sku,
                "item_code": serial,
                "label_type": "PRODUCT",
                "serial": serial,
                "payload": f"HN1|SKU={sku}|ITEM={serial}|SER={serial}",
            })

        body = json.dumps({
            "job_id": job_id,
            "printer_code": "A4-WMS",
            "label_size": "A4",
            "label": {
                "template": "INBOUND_QR_A4",
                "columns": 2,
                "rows": 3,
                "pages": [items[:6], items[6:]],
            },
        })
        headers = {"Authorization": token, "Idempotency-Key": job_id}
        with TemporaryDirectory() as directory:
            state = Path(directory) / "jobs.sqlite"
            document = Path(directory) / "captured.pdf"
            with closing(sqlite3.connect(state)) as db, db:
                db.execute("CREATE TABLE jobs (id TEXT PRIMARY KEY, digest TEXT NOT NULL, status TEXT NOT NULL)")
            with ThreadingHTTPServer(("127.0.0.1", 0), agent.PrintHandler) as server:
                server.authorization = token.encode()
                server.printers = {"A4-WMS": "test-queue"}
                server.state = state
                server.sumatra = None
                thread = threading.Thread(target=server.serve_forever, daemon=True)
                thread.start()

                def send(request_headers):
                    client = http.client.HTTPConnection("127.0.0.1", server.server_port, timeout=10)
                    try:
                        client.request("POST", "/print", body, request_headers)
                        response = client.getresponse()
                        return response.status, json.loads(response.read())
                    finally:
                        client.close()

                try:
                    with patch.object(agent, "submit", side_effect=lambda queue, path, exe: shutil.copyfile(path, document)) as submit:
                        self.assertEqual(send({})[0], 401)
                        expected = (200, {"success": True, "job_id": job_id})
                        self.assertEqual(send(headers), expected)
                        self.assertEqual(send(headers), expected)
                        submit.assert_called_once()
                        self.assertEqual(submit.call_args.args[0], "test-queue")
                    pdf = document.read_bytes()
                    self.assertTrue(pdf.startswith(b"%PDF"))
                    self.assertRegex(pdf, rb"/Count 2\b")
                finally:
                    server.shutdown()
                    thread.join(timeout=5)


if __name__ == "__main__":
    unittest.main()
