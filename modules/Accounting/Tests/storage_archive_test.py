#!/usr/bin/env python3
"""Verify differential file inventory and binlog cut boundaries."""
import argparse
import hashlib
from pathlib import Path
import struct
import sys
import tempfile
import unittest
import zipfile
import zlib

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "Operations"))
import binlog_archive as binlogs
import server_backup as backup
import storage_archive as storage


class StorageArchiveTest(unittest.TestCase):
    private = "storage/accounting/private"
    copy = private + "/original.bin"
    amended = private + "/note.txt"
    dropped = "storage/uploads/expired.txt"
    limit = 1024 * 1024
    installation = "cf753da6-2faa-49fb-bfb0-d4fac45ebaab"

    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory(prefix="sab-storage-test-")
        self.addCleanup(self.temporary.cleanup)
        self.root = Path(self.temporary.name)
        self.source = self.root / "source"
        self.base = self.root / "base"
        self.stage = self.root / "stage"
        self.roots = {name: self.source / name for name in storage.TREES}
        for path in self.roots.values():
            path.mkdir(parents=True)
        for name, contents in [(self.copy, b"original"), (self.amended, b"old"), (self.dropped, b"expired")]:
            (self.source / name).write_bytes(contents)
        self.base_entries = storage.stage_storage(self.roots, self.base, {}, self.limit)
        (self.source / self.amended).write_bytes(b"new")
        (self.source / self.dropped).unlink()
        (self.source / self.private / "legacy.recovery.json").write_bytes(b"signed-receipt")
        self.entries = storage.stage_storage(self.roots, self.stage, self.base_entries, self.limit)
        self.reference = {"installation_id": self.installation}
        self.position = {"file": "mysql-bin.000001", "position": 278, "server_uuid": self.installation, "prefix_sha256": "a" * 64}
        snapshot = {
            "format": backup.SNAPSHOT_FORMAT, "installation_id": self.installation, "captured_at": "2026-11-18T10:31:00Z",
            "schemas": ["registry", "tenant_fixture"], "binlog": self.position,
            "coordination": {"sql_global_read_lock": True, "declared_writers_stopped": 1},
        }
        self.manifest = {"snapshot": snapshot, "entries": self.base_entries}
        delta = {"format": storage.FORMAT, "cut_id": self.installation, "origin": self.reference, "snapshot": snapshot, "entries": self.entries}
        self.metadata = backup.canonical_json(delta)
        self.receipt = {"cut_id": self.installation, "binlog": self.position, "manifest_sha256": hashlib.sha256(self.metadata).hexdigest()}
        self.args = argparse.Namespace(installation=self.installation)

    def packed(self, *extra):
        target = self.root / "cut.zip"
        with zipfile.ZipFile(target, "w") as bundle:
            bundle.writestr("manifest.json", self.metadata)
            for name in storage.changed_files(self.entries, self.base_entries):
                bundle.write(self.stage / name, name)
            for name in extra:
                bundle.writestr(name, b"extra")
        return zipfile.ZipFile(target)

    def restore(self, bundle, target):
        entries, files, _ = storage.verified_delta(bundle, self.args, self.receipt, self.reference, self.manifest, self.limit)
        target.mkdir()
        storage.reassemble(bundle, entries, files, self.base, target)

    def test_reassembles_same_size_changes_and_preserves_removals_and_receipts(self):
        self.assertEqual({self.amended, self.private + "/legacy.recovery.json"}, storage.changed_files(self.entries, self.base_entries))
        self.assertFalse((self.stage / self.copy).exists())
        output = self.root / "output"
        with self.packed() as pack:
            self.restore(pack, output)
        self.assertEqual(b"original", (output / self.copy).read_bytes())
        self.assertEqual(b"new", (output / self.amended).read_bytes())
        self.assertEqual(b"signed-receipt", (output / self.private / "legacy.recovery.json").read_bytes())
        self.assertFalse((output / self.dropped).exists())

    def test_rejects_changed_baseline_and_symlink(self):
        with self.packed() as pack:
            original = self.base / self.copy
            original.write_bytes(b"different")
            with self.assertRaisesRegex(backup.BackupError, "tamaño"):
                self.restore(pack, self.root / "wrong-size")
            original.write_bytes(b"tampered")
            with self.assertRaisesRegex(backup.BackupError, "inventario"):
                self.restore(pack, self.root / "wrong-digest")
            original.unlink()
            original.symlink_to(self.source / self.copy)
            with self.assertRaises(OSError):
                self.restore(pack, self.root / "linked")

    def test_rejects_unknown_archive_member_and_orphan_path(self):
        with self.packed("../expediente.txt") as pack, self.assertRaisesRegex(backup.BackupError, "diferencias"):
            self.restore(pack, self.root / "output")
        invalid = {**self.entries, self.private + "/missing/child": storage.DIR}
        with self.assertRaisesRegex(backup.BackupError, "directorio"):
            storage.storage_entries(invalid, self.limit)

    def test_prefix_requires_exact_binlog_event_boundary(self):
        output = self.root / "mysql-bin.000001"

        def event(kind, data, position):
            size = 19 + len(data) + 4
            content = struct.pack("<IBIIIH", 0, kind, 71, size, position + size, 0) + data
            return content + zlib.crc32(content).to_bytes(4, "little")

        content = b"\xfe\x62\x69\x6e"
        content += event(15, bytes(19) + b"\x01", len(content))
        start = len(content)
        content += event(16, bytes(8), len(content))
        finish = len(content)
        content += event(4, struct.pack("<Q", 4) + b"mysql-bin.000002", len(content))
        output.write_bytes(content)
        binlogs.binlog_structure(output, start, "mysql-bin.000002", finish)
        with self.assertRaisesRegex(backup.BackupError, "posiciones"):
            binlogs.binlog_structure(output, start, "mysql-bin.000002", finish - 1)
        modified = bytearray(content)
        modified[start + 20] ^= 1
        output.write_bytes(modified)
        with self.assertRaisesRegex(backup.BackupError, "checksum"):
            binlogs.binlog_structure(output, start, "mysql-bin.000002", finish)


if __name__ == "__main__":
    unittest.main()
