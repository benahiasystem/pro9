#!/usr/bin/env python3
"""Verify publication recovery and freshness without production scheduling."""
import argparse
import datetime as dt
import json
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "Operations"))
import backup_cycle as cycle
import server_backup as backup


class BackupCycleTest(unittest.TestCase):
    cut_id = "70af82cc-898b-48de-8e42-4c090757f3b5"
    cut_digest = "c" * 64
    segment_digest = "f" * 64
    binlog = {"file": "test-bin.000002", "position": 413, "prefix_sha256": "b" * 64, "server_uuid": cut_id}

    def setUp(self):
        directory = tempfile.TemporaryDirectory(prefix="sab-cycle-test-")
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name)
        self.args = argparse.Namespace(cuts=self.root / "cuts", chain=self.root / "chain",
                                       state=self.root / "state.json", max_age_seconds=60)
        self.args.cuts.mkdir()
        self.args.chain.mkdir()
        self.signed_at = dt.datetime.now(dt.timezone.utc).replace(microsecond=0)
        self.receipt = {"cut_id": self.cut_id, "binlog": self.binlog, "captured_at": self.signed_at.isoformat().replace("+00:00", "Z")}
        self.confirmed = {"cut_id": self.cut_id, "cut_receipt_sha256": self.cut_digest, "segment_receipt_sha256": self.segment_digest}
        self.initial = {"format": cycle.FORMAT, "latest": None, "pending": None}

    def test_status_uses_signed_age_and_keeps_pending_visible(self):
        clock = lambda seconds: self.signed_at + dt.timedelta(seconds=seconds)
        with patch.object(cycle, "archive_state"), patch.object(cycle, "latest_cut", return_value={**self.receipt, **self.confirmed}):
            pending = {**self.initial, "pending": self.cut_id}
            self.assertEqual("pending", cycle.status(self.args, {}, "", pending, now=clock(20))["status"])
            self.assertFalse(cycle.status(self.args, {}, "", pending, now=clock(61))["within_age_limit"])
            self.assertEqual("healthy", cycle.status(self.args, {}, "", self.initial, now=clock(60))["status"])
            self.assertEqual("overdue", cycle.status(self.args, {}, "", self.initial, now=clock(61))["status"])
            with self.assertRaisesRegex(backup.BackupError, "reloj"):
                cycle.status(self.args, {}, "", self.initial, now=clock(-1))

    def test_failed_archiving_leaves_the_same_storage_cut_available_to_resume(self):
        def save_cut(options):
            self.assertEqual(self.cut_id, options.cut_id)
            options.output.mkdir()
            (options.output / "staged").write_bytes(b"retained")

        fail = backup.BackupError("archival interrupted")
        with patch.object(cycle.uuid, "uuid4", return_value=self.cut_id), patch.object(cycle, "latest_cut", return_value=None), \
             patch.object(cycle, "archive_state"), patch.object(cycle.storage, "capture", side_effect=save_cut) as capture, \
             patch.object(cycle, "read_cut", return_value=(self.receipt, self.cut_digest)), \
             patch.object(cycle.binlogs, "archive", side_effect=(fail, None)), \
             patch.object(cycle, "verified_chain", return_value=self.segment_digest):
            with self.assertRaisesRegex(backup.BackupError, "interrupted"):
                cycle.run(self.args, {}, "", self.initial)
            persisted = json.loads(self.args.state.read_text())
            self.assertEqual(self.cut_id, persisted["pending"])
            self.assertIsNone(persisted["latest"])
            self.assertTrue(cycle.run(self.args, {}, "", persisted)["resumed"])

        self.assertEqual(1, capture.call_count)
        self.assertEqual(b"retained", (self.args.cuts / self.cut_id / "staged").read_bytes())
        self.assertEqual({**self.initial, "latest": self.confirmed}, json.loads(self.args.state.read_text()))

    def test_chain_rejects_absent_boundary_and_a_damaged_earlier_segment(self):
        previous = self.args.chain / "test-bin.000001"
        current = self.args.chain / self.binlog["file"]
        for folder in [previous, current]:
            folder.mkdir()
            (folder / "segment.gpg").write_bytes(folder.name.encode())
        older = {"encrypted_sha256": backup.file_digest(previous / "segment.gpg")}
        last = {"encrypted_sha256": backup.file_digest(current / "segment.gpg")}
        entries = [(previous, older, "1" * 64), (current, last, self.segment_digest)]
        with patch.object(cycle.binlogs, "receipt_list", return_value=(entries, None)):
            with self.assertRaisesRegex(backup.BackupError, "límite exacto"):
                cycle.verified_chain(self.args, {}, "", self.receipt, self.segment_digest)
            last["storage_boundary"] = self.binlog
            self.assertEqual(self.segment_digest, cycle.verified_chain(self.args, {}, "", self.receipt, self.segment_digest))
            (previous / "segment.gpg").write_bytes(b"truncated")
            with self.assertRaisesRegex(backup.BackupError, "necesario"):
                cycle.verified_chain(self.args, {}, "", self.receipt, self.segment_digest)


if __name__ == "__main__":
    unittest.main()
