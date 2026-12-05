#!/usr/bin/env python3
"""Checks the backup format with independent, disposable GnuPG keys."""
import base64
import hashlib
import json
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest
import uuid
import zipfile

COMMAND = Path(__file__).resolve().parents[1] / "Operations/server_backup.py"


class ServerBackupTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.temporary = tempfile.TemporaryDirectory(prefix="accounting-backup-test-")
        cls.root = Path(cls.temporary.name)
        cls.signing = cls.root / "signing"
        cls.recovery = cls.root / "recovery"
        cls.signing.mkdir(mode=0o700)
        cls.recovery.mkdir(mode=0o700)
        cls.gpg(cls.signing, "--quick-generate-key", "Backup Fixture <signer@example.invalid>", "ed25519", "cert", "1d")
        cls.gpg(cls.recovery, "--quick-generate-key", "Restore Fixture <recovery@example.invalid>", "ed25519", "cert", "1d")
        cls.signer = cls.key(cls.signing)
        cls.gpg(cls.signing, "--quick-add-key", cls.signer, "ed25519", "sign", "1d")
        cls.recipient = cls.key(cls.recovery)
        cls.gpg(cls.recovery, "--quick-add-key", cls.recipient, "cv25519", "encr", "1d")
        cls.gpg(cls.signing, "--import", data=cls.gpg(cls.recovery, "--export", cls.recipient))
        cls.gpg(cls.recovery, "--import", data=cls.gpg(cls.signing, "--export", cls.signer))

    @classmethod
    def tearDownClass(cls):
        if shutil.which("gpgconf"):
            for keyring in (cls.signing, cls.recovery):
                subprocess.run(["gpgconf", "--homedir", str(keyring), "--kill", "gpg-agent"], check=False, capture_output=True)
        cls.temporary.cleanup()

    @staticmethod
    def gpg(home, *args, data=None):
        cmd = ["gpg", "--no-options", "--homedir", str(home), "--batch", "--no-tty", "--pinentry-mode", "loopback", "--passphrase", "", *args]
        return subprocess.run(cmd, input=data, check=True, capture_output=True).stdout

    @classmethod
    def key(cls, home):
        result = cls.gpg(home, "--with-colons", "--list-secret-keys").decode()
        return next(row.split(":")[9] for row in result.splitlines() if row.startswith("fpr:"))

    def setUp(self):
        self.case = Path(tempfile.mkdtemp(dir=self.root))
        self.source = self.case / "source"
        self.offsite = self.case / "offsite"
        self.offsite.mkdir()
        self.installation = str(uuid.uuid4())
        for name in ["database", "configuration", "recovery", "storage/tenants", "storage/accounting/private", "storage/uploads"]:
            (self.source / name).mkdir(parents=True)
        source = {
            "format": "accounting.sab-server-snapshot.v1", "installation_id": self.installation,
            "captured_at": "2026-11-18T10:00:00Z", "schemas": ["registry", "tenant_synthetic"],
            "binlog": {"file": "mysql-bin.000001", "position": 973},
        }
        (self.source / "capture.json").write_text(json.dumps(source))
        (self.source / "database/sab.sql").write_text("CREATE DATABASE tenant_synthetic;\n")
        (self.source / "configuration/sab.env").write_text("APP_KEY=base64:" + base64.b64encode(bytes(range(32))).decode() + "\nLABEL=FICTIONAL_ENCRYPTED_CONFIGURATION_TEST\n")
        (self.source / "recovery/workspace-ed25519.seed").write_bytes(bytes(range(32)))
        (self.source / "storage/accounting/private/anexo revisión.pdf").write_bytes(b"%PDF-ficticio")
        self.backup = self.offsite / "fixture.gpg"

    def run_cli(self, action, output, extra=None):
        values = {
            "signer": self.signer, "installation": self.installation, "output": str(output), "max-mib": "64",
            **({"source": str(self.source), "recipient": self.recipient, "keyring": str(self.signing)}
               if action == "create" else {"input": str(self.backup), "keyring": str(self.recovery)}),
            **(extra or {}),
        }
        params = [f"--{key}={value}" if value else f"--{key}" for key, value in values.items()]
        return subprocess.run([sys.executable, "-B", str(COMMAND), action, *params], capture_output=True, text=True, check=False)

    def pack(self):
        result = self.run_cli("create", self.backup)
        self.assertEqual(0, result.returncode, result.stderr)
        return json.loads(result.stdout)

    def test_postgres_snapshot_round_trips_from_independent_destination(self):
        capture = {
            "format": "accounting.sab-postgresql-snapshot.v1",
            "installation_id": self.installation,
            "captured_at": "2026-12-03T10:00:00Z",
        }
        (self.source / "capture.json").write_text(json.dumps(capture))
        (self.source / "database/sab.sql").unlink()
        shutil.rmtree(self.source / "storage")
        package = self.source / "database/sab.zip"
        entries = {
            "databases/registry.dump": b"Synthetic central dump",
            "databases/tenant_fixture.dump": b"Synthetic tenant dump",
            "files/tenant_fixture/accounting/anexo.pdf": b"%PDF-ficticio",
        }
        manifest = {
            "format_version": 1,
            "databases": ["registry", "tenant_fixture"],
            "accounting_tenant_storage": ["tenant_fixture"],
            "files": {name: {"sha256": hashlib.sha256(data).hexdigest(), "size": len(data)}
                      for name, data in entries.items()},
            "engine": "postgresql",
            "server_version": "17.11",
            "global_coherent": False,
            "consistency": "per-database",
        }
        def write_package():
            with zipfile.ZipFile(package, "w") as archive:
                archive.writestr("manifest.json", json.dumps(manifest))
                for name, data in entries.items():
                    archive.writestr(name, data)

        write_package()
        rejected = self.run_cli("create", self.backup, {"postgres": ""})
        self.assertNotEqual(0, rejected.returncode)
        self.assertFalse(self.backup.exists())

        manifest.update(global_coherent=True, consistency="quiesced")
        write_package()
        expected = package.read_bytes()
        result = self.run_cli("create", self.backup, {"postgres": ""})
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertNotIn(expected, self.backup.read_bytes())
        shutil.rmtree(self.source)
        destination = self.case / "restored"
        result = self.run_cli("restore", destination)
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(expected, (destination / "snapshot/database/sab.zip").read_bytes())
        self.assertEqual(bytes(range(32)), (destination / "snapshot/recovery/workspace-ed25519.seed").read_bytes())
        self.assertIn(b"FICTIONAL_ENCRYPTED_CONFIGURATION_TEST", (destination / "snapshot/configuration/sab.env").read_bytes())

    def test_encrypted_snapshot_recovers_storage_sql_and_configuration(self):
        capture = self.pack()
        self.assertNotIn(b"FICTIONAL_ENCRYPTED_CONFIGURATION_TEST", self.backup.read_bytes())
        destination = self.case / "restored"
        recovered = self.run_cli("restore", destination)
        self.assertEqual(0, recovered.returncode, recovered.stderr)
        self.assertEqual(capture, json.loads(recovered.stdout))
        manifest = json.loads((destination / "snapshot/manifest.json").read_text())
        self.assertEqual(973, manifest["snapshot"]["binlog"]["position"])
        for name in manifest["entries"]:
            original, copy = self.source / name, destination / "snapshot" / name
            if original.is_dir():
                self.assertTrue(copy.is_dir())
            else:
                self.assertEqual(original.read_bytes(), copy.read_bytes())
                self.assertEqual(0o600, copy.stat().st_mode & 0o777)
        self.assertNotEqual(0, self.run_cli("restore", destination).returncode)
        previous = self.backup.read_bytes()
        self.assertNotEqual(0, self.run_cli("create", self.backup).returncode)
        self.assertEqual(previous, self.backup.read_bytes())

    def test_wrong_signer_wrong_installation_and_altered_ciphertext_leave_no_restore(self):
        self.pack()
        destination = self.case / "restored"
        for invalid in [{"signer": self.recipient}, {"installation": str(uuid.uuid4())}]:
            self.assertNotEqual(0, self.run_cli("restore", destination, invalid).returncode)
            self.assertFalse(destination.exists())
        content = bytearray(self.backup.read_bytes())
        content[len(content) // 2] ^= 128
        self.backup.write_bytes(content)
        self.assertNotEqual(0, self.run_cli("restore", destination).returncode)
        self.assertFalse(destination.exists())

    def test_rejects_links_and_keeps_the_checkpoint_external(self):
        path = self.source / "storage/tenants/link"
        path.symlink_to(self.source / "configuration/sab.env")
        self.assertNotEqual(0, self.run_cli("create", self.backup).returncode)
        self.assertFalse(self.backup.exists())
        path.unlink()
        (self.source / "storage/accounting/native-publication").mkdir()
        self.assertNotEqual(0, self.run_cli("create", self.backup).returncode)
        self.assertFalse(self.backup.exists())

    def test_refuses_an_unusable_recovery_seed_or_environment_key(self):
        seed = self.source / "recovery/workspace-ed25519.seed"
        seed.write_bytes(b"short")
        self.assertNotEqual(0, self.run_cli("create", self.backup).returncode)
        self.assertFalse(self.backup.exists())
        seed.write_bytes(bytes(range(32)))
        (self.source / "configuration/sab.env").write_text("APP_KEY=\nSEED_SCOPE=ficticio\n")
        self.assertNotEqual(0, self.run_cli("create", self.backup).returncode)
        self.assertFalse(self.backup.exists())

    def test_public_anchor_is_signed_and_bound_to_the_verified_base(self):
        capture_path = self.source / "capture.json"
        capture = json.loads(capture_path.read_text())
        capture["binlog"].update({"server_uuid": str(uuid.uuid4()), "prefix_sha256": "1" * 64})
        capture_path.write_text(json.dumps(capture))
        anchor = self.offsite / "anchor.json"
        inventory = self.offsite / "private-inventory.json"
        self.assertNotEqual(0, self.run_cli("create", self.backup, {"manifest-copy": str(inventory)}).returncode)
        self.assertFalse(self.backup.exists())
        packaged = self.run_cli("create", self.backup, {"anchor": str(anchor), "manifest-copy": str(inventory)})
        self.assertEqual(0, packaged.returncode, packaged.stderr)
        self.assertEqual(0o600, inventory.stat().st_mode & 0o777)
        recovered = self.case / "recovered"
        self.assertEqual(0, self.run_cli("restore", recovered).returncode)
        self.assertEqual(json.loads(inventory.read_text()), json.loads((recovered / "snapshot/manifest.json").read_text()))
        chain = self.offsite / "chain"
        chain.mkdir()
        destination = self.case / "logs"
        command = [sys.executable, "-B", str(COMMAND.with_name("binlog_archive.py")), "prepare", "--anchor=" + str(anchor),
                   "--chain=" + str(chain), "--keyring=" + str(self.recovery), "--signer=" + self.signer,
                   "--installation=" + self.installation, "--base-manifest=" + str(recovered / "snapshot/manifest.json"),
                   "--through=mysql-bin.000001", "--receipt-sha256=" + "2" * 64, "--output=" + str(destination)]
        result = subprocess.run(command, capture_output=True, text=True, check=False)
        self.assertNotEqual(0, result.returncode)
        self.assertIn("La cadena no llega", result.stderr)
        manifest_path = recovered / "snapshot/manifest.json"
        original = manifest_path.read_bytes()
        changed = json.loads(original)
        changed["entries"]["database/sab.sql"]["sha256"] = "3" * 64
        manifest_path.write_text(json.dumps(changed))
        result = subprocess.run(command, capture_output=True, text=True, check=False)
        self.assertNotEqual(0, result.returncode)
        self.assertIn("no corresponde al ancla", result.stderr)
        manifest_path.write_bytes(original)
        sql = recovered / "snapshot/database/sab.sql"
        sql.write_text("SELECT 'Otro respaldo ficticio';\n")
        result = subprocess.run(command, capture_output=True, text=True, check=False)
        self.assertNotEqual(0, result.returncode)
        self.assertIn("El SQL de la base recuperada cambió", result.stderr)
        signed = json.loads(anchor.read_text())
        signature = bytearray(base64.b64decode(signed["signature"]))
        signature[-1] ^= 1
        signed["signature"] = base64.b64encode(signature).decode()
        anchor.write_text(json.dumps(signed))
        result = subprocess.run(command, capture_output=True, text=True, check=False)
        self.assertNotEqual(0, result.returncode)
        self.assertIn("autoridad del recibo", result.stderr)
        self.assertFalse(destination.exists())


if __name__ == "__main__":
    unittest.main()
