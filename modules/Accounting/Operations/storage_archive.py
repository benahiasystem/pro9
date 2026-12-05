#!/usr/bin/env python3
"""Capture file changes from a SAB base and recover them at an exact MySQL cut."""
import argparse
import datetime as dt
import hashlib
import os
from pathlib import Path, PurePosixPath
import shutil
import stat
import struct
import sys
import tempfile
import uuid
import zipfile

import binlog_archive as binlogs
import server_backup as backup

FORMAT = "accounting.sab-storage-delta.v1"
RECEIPT = "accounting.sab-storage-cut.v1"
TREES = {
    "storage/tenants": "tenant_files",
    "storage/accounting/private": "private_files",
    "storage/uploads": "public_uploads",
}
MATERIAL = {
    "configuration/sab.env": "configuration",
    "recovery/workspace-ed25519.seed": "workspace_seed",
}
DIR = {"kind": "directory"}
ZIP_OVERHEAD = 4 * backup.MAX_MANIFEST + 128 * backup.MAX_ENTRIES


def tree_root(name):
    backup.logical_name(name)
    root = next((root for root in TREES if name == root or name.startswith(root + "/")), None)
    backup.require(root is not None, "La referencia del corte está fuera del almacenamiento de SAB.")
    return root


def storage_entries(entries, limit):
    backup.require(isinstance(entries, dict) and len(entries) <= backup.MAX_ENTRIES and
                   all(entries.get(root) == DIR for root in TREES), "El corte carece de los tres árboles de SAB.")
    total = 0
    for name, entry in entries.items():
        root = tree_root(name)
        parts = PurePosixPath(name)
        backup.require(name == root or entries.get(parts.parent.as_posix()) == DIR, "Falta un directorio del corte.")
        if entry != DIR:
            backup.require(isinstance(entry, dict) and set(entry) == {"kind", "bytes", "sha256"} and
                           entry["kind"] == "file" and type(entry["bytes"]) is int and entry["bytes"] >= 0 and
                           binlogs.digest_value(entry["sha256"]), "Un archivo tiene metadatos inválidos.")
            total += entry["bytes"]
    backup.require(total <= limit, "El almacenamiento del corte supera el límite configurado.")
    return total


def base_storage(manifest, limit):
    entries = {name: entry for name, entry in manifest["entries"].items()
               if any(name == root or name.startswith(root + "/") for root in TREES)}
    storage_entries(entries, limit)
    return entries


def changed_files(entries, base):
    return {name for name, entry in entries.items() if entry != DIR and entry != base.get(name)}


def stage_storage(sources, stage, base, limit):
    entries = {}
    total = 0

    def visit(path, name):
        nonlocal total
        tree_root(name)
        backup.require(len(entries) < backup.MAX_ENTRIES, "La captura supera el límite de entradas.")
        current = path.lstat()
        if stat.S_ISDIR(current.st_mode):
            entries[name] = DIR
            for child in sorted(path.iterdir()):
                visit(child, f"{name}/{child.name}")
        else:
            with backup.open_source(path) as (stream, info):
                backup.require(backup.identity(info) == backup.identity(current), "Un archivo cambió antes de leerlo.")
                total += info.st_size
                backup.require(total <= limit, "El almacenamiento del corte supera el límite configurado.")
                prior = base.get(name, {})
                if prior.get("bytes") == info.st_size:
                    digest = hashlib.file_digest(stream, "sha256").hexdigest()
                    if digest == prior["sha256"]:
                        backup.require(backup.identity(path.lstat()) == backup.identity(current), "El almacenamiento cambió durante la captura.")
                        entries[name] = prior
                        return
                    stream.seek(0)
                target = stage / name
                target.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
                with target.open("xb") as output:
                    hashed = backup.HashingReader(stream)
                    shutil.copyfileobj(hashed, output, backup.BLOCK)
                    backup.require(output.tell() == info.st_size, "Un archivo cambió durante la captura.")
                entries[name] = {"kind": "file", "bytes": info.st_size, "sha256": hashed.digest.hexdigest()}
        backup.require(backup.identity(path.lstat()) == backup.identity(current), "El almacenamiento cambió durante la captura.")

    for name, folder in sources.items():
        backup.require(folder.is_dir() and not folder.is_symlink(), "Falta un árbol de almacenamiento original.")
        visit(folder, name)
    return entries


def cut_reference(anchor, digest):
    return {**binlogs.shared_fields(anchor), "anchor_sha256": digest}


def assert_coordinate(position, anchor):
    backup.require(isinstance(position, dict) and set(position) == {"file", "position", "server_uuid", "prefix_sha256"} and
                   position["server_uuid"] == anchor["binlog"]["server_uuid"] and
                   type(position["position"]) is int and position["position"] >= 4 and
                   binlogs.digest_value(position["prefix_sha256"]), "El corte de archivos no identifica el MySQL de origen.")
    stem, number = backup.log_name(position["file"]).rsplit(".", 1)
    base_stem, base_number = anchor["binlog"]["file"].rsplit(".", 1)
    backup.require(stem == base_stem and (int(number), position["position"]) >= (int(base_number), anchor["binlog"]["position"]),
                   "El corte de archivos precede al respaldo base o usa otra secuencia de binlogs.")


def publish(args, stage, destination, manifest, changed):
    metadata = backup.canonical_json(manifest)
    backup.require(len(metadata) <= backup.MAX_MANIFEST, "El inventario del almacenamiento supera su límite.")
    pack = stage / "delta.zip"
    with zipfile.ZipFile(pack, "x", compression=zipfile.ZIP_STORED) as output:
        output.writestr("manifest.json", metadata)
        for name in sorted(changed):
            entry = manifest["entries"][name]
            with backup.open_source(stage / name) as (stream, info):
                backup.require(info.st_size == entry["bytes"], "Cambió un archivo preparado para el corte.")
                with output.open(name, "w", force_zip64=info.st_size >= zipfile.ZIP64_LIMIT) as target:
                    hashed = backup.HashingReader(stream)
                    shutil.copyfileobj(hashed, target, backup.BLOCK)
                backup.require(hashed.digest.hexdigest() == entry["sha256"], "Cambió un archivo preparado para el corte.")
    with tempfile.TemporaryDirectory(prefix=".sab-storage-cut-", dir=destination.parent) as temporary:
        ready = Path(temporary) / "ready"
        ready.mkdir(mode=0o700)
        encrypted = ready / "delta.gpg"
        binlogs.encrypted_segment(args, pack, encrypted)
        receipt = {**manifest["origin"], "format": RECEIPT, "cut_id": manifest["cut_id"], "binlog": manifest["snapshot"]["binlog"],
                   "captured_at": manifest["snapshot"]["captured_at"],
                   "manifest_sha256": hashlib.sha256(metadata).hexdigest(),
                   "encrypted_sha256": backup.file_digest(encrypted), "plaintext_bytes": pack.stat().st_size}
        envelope = backup.receipt_bytes(args, receipt)
        with (ready / "receipt.json").open("xb") as output:
            output.write(envelope)
            output.flush()
            os.fsync(output.fileno())
        backup.sync_directory(ready)
        backup.publish_directory(ready, destination)
        backup.sync_directory(destination.parent)
    return {**receipt, "receipt_sha256": hashlib.sha256(envelope).hexdigest(),
            "added_or_changed_files": len(changed)}


def capture(args):
    anchor, digest = binlogs.load_anchor(args)
    manifest = binlogs.verified_base(args, anchor, require_sql=False)
    backup.require(args.schema == manifest["snapshot"]["schemas"], "El inventario de tenants cambió. Prepara una nueva base de SAB.")
    destination = args.output.absolute()
    parent = backup.require_destination_parent(destination)
    backup.require(not destination.exists() and not destination.is_symlink(), "Selecciona un destino nuevo para el corte.")
    sources = {name: getattr(args, attr) for name, attr in TREES.items()}
    roots = [root.resolve() for root in sources.values()]
    backup.require(not any(parent.is_relative_to(root) or args.staging.resolve().is_relative_to(root) for root in roots) and
                   not parent.is_relative_to(args.staging.resolve()), "Separa destino, captura temporal y almacenamiento original.")
    limit = args.max_mib * backup.BLOCK
    base = base_storage(manifest, limit)
    args.with_binlog = True
    writers = backup.capture_writers(args)
    with tempfile.TemporaryDirectory(prefix="sab-storage-", dir=args.staging) as temporary:
        stage = Path(temporary)
        with backup.locked_mysql(args) as position:
            assert_coordinate(position, anchor)
            captured = dt.datetime.now(dt.timezone.utc).isoformat(timespec="seconds").replace("+00:00", "Z")
            for name, attr in MATERIAL.items():
                backup.require(backup.file_digest(getattr(args, attr)) == manifest["entries"][name]["sha256"],
                               "La configuración o semilla cambió. Prepara una nueva base de SAB.")
            entries = stage_storage(sources, stage, base, limit)
            backup.require(writers == backup.writer_states(args.writer, args.mysql), "Un escritor cambió durante el corte de archivos.")
        snapshot = {"format": backup.SNAPSHOT_FORMAT, "installation_id": args.installation, "captured_at": captured,
                    "schemas": args.schema, "binlog": position,
                    "coordination": {"sql_global_read_lock": True, "declared_writers_stopped": len(writers)}}
        cut_id = getattr(args, "cut_id", None)
        delta = {"format": FORMAT, "cut_id": backup.canonical_uuid(cut_id) if cut_id is not None else str(uuid.uuid4()),
                 "origin": cut_reference(anchor, digest),
                 "snapshot": snapshot, "entries": entries}
        return publish(args, stage, destination, delta, changed_files(entries, base))


def verified_cut(args, anchor, digest, limit):
    backup.require(args.cut.is_dir() and not args.cut.is_symlink(), "Selecciona el directorio del corte firmado.")
    receipt, observed = backup.read_receipt(args, args.cut / "receipt.json")
    reference = cut_reference(anchor, digest)
    backup.require(binlogs.digest_value(args.cut_receipt_sha256) and observed == args.cut_receipt_sha256 and
                   receipt.get("format") == RECEIPT and all(receipt.get(key) == value for key, value in reference.items()),
                   "El corte no coincide con el recibo externo o con su respaldo base.")
    backup.canonical_uuid(receipt.get("cut_id"))
    assert_coordinate(receipt.get("binlog"), anchor)
    size = receipt.get("plaintext_bytes")
    backup.require(type(size) is int and 0 < size <= limit + ZIP_OVERHEAD and binlogs.digest_value(receipt.get("manifest_sha256")) and
                   binlogs.digest_value(receipt.get("encrypted_sha256")) and
                   backup.file_digest(args.cut / "delta.gpg") == receipt["encrypted_sha256"], "El paquete cifrado del corte cambió.")
    return receipt, reference


def verified_delta(bundle, args, receipt, reference, manifest, limit):
    files = {}
    for member in bundle.infolist():
        backup.require(member.filename not in files and len(files) <= backup.MAX_ENTRIES and
                       member.compress_type == zipfile.ZIP_STORED and not member.is_dir() and
                       not (member.flag_bits & 1) and stat.S_IFMT(member.external_attr >> 16) in {0, stat.S_IFREG},
                       "El paquete de archivos contiene entradas inválidas o repetidas.")
        files[member.filename] = member
    metadata_file = files.pop("manifest.json", None)
    backup.require(metadata_file is not None and 0 < metadata_file.file_size <= backup.MAX_MANIFEST, "Falta el inventario del corte.")
    metadata = bundle.read(metadata_file)
    backup.require(hashlib.sha256(metadata).hexdigest() == receipt["manifest_sha256"], "El inventario del corte cambió.")
    delta = backup.read_json(metadata)
    backup.require(set(delta) == {"format", "cut_id", "origin", "snapshot", "entries"} and
                   delta["format"] == FORMAT and delta["cut_id"] == receipt["cut_id"] and delta["origin"] == reference,
                   "El inventario pertenece a otro corte.")
    snapshot = backup.snapshot(backup.canonical_json(delta["snapshot"]), args.installation)
    backup.require(snapshot.get("binlog") == receipt["binlog"] and snapshot.get("coordination") and
                   snapshot["captured_at"] == receipt.get("captured_at", snapshot["captured_at"]) and
                   snapshot["schemas"] == manifest["snapshot"]["schemas"], "El inventario y la coordenada del corte discrepan.")
    entries = delta["entries"]
    total = storage_entries(entries, limit)
    backup.require(set(files) == changed_files(entries, base_storage(manifest, limit)) and
                   all(entry.file_size == entries[name]["bytes"] for name, entry in files.items()),
                   "Los archivos del paquete no coinciden con las diferencias del corte.")
    return entries, files, total


def base_file(base, name):
    backup.require(base.is_dir() and not base.is_symlink(), "El almacenamiento base debe ser un árbol verificado.")
    path = base
    for part in PurePosixPath(name).parts[:-1]:
        path /= part
        backup.require(path.is_dir() and not path.is_symlink(), "El almacenamiento base conserva una ruta inválida.")
    return path / PurePosixPath(name).name


def reassemble(bundle, entries, files, base, output):
    folders = [output]
    for name, entry in sorted(entries.items()):
        target = output / name
        if entry == DIR:
            target.mkdir(mode=0o700, parents=True)
            folders.append(target)
            continue
        if name in files:
            source = bundle.open(files[name])
        else:
            source = backup.open_source(base_file(base, name))
        with source as selected, target.open("xb") as result:
            if name in files:
                stream = selected
            else:
                stream, info = selected
                backup.require(info.st_size == entry["bytes"], "Un archivo de la base ya no tiene el tamaño conservado.")
            hashed = backup.HashingReader(stream)
            remaining = entry["bytes"]
            while remaining:
                chunk = hashed.read(min(backup.BLOCK, remaining))
                backup.require(chunk, "Un archivo se truncó durante la recuperación.")
                result.write(chunk)
                remaining -= len(chunk)
            backup.require(not hashed.read(1) and hashed.digest.hexdigest() == entry["sha256"],
                           "Un archivo recuperado no coincide con el inventario del corte.")
            result.flush()
            os.fsync(result.fileno())
    for folder in reversed(folders):
        backup.sync_directory(folder)
    for folder in ("storage/accounting", "storage"):
        backup.sync_directory(output / folder)


def prepare(args):
    anchor, digest = binlogs.load_anchor(args)
    manifest = binlogs.verified_base(args, anchor)
    limit = args.max_mib * backup.BLOCK
    receipt, reference = verified_cut(args, anchor, digest, limit)
    destination = args.output.absolute()
    parent = backup.require_destination_parent(destination)
    base = args.base_manifest.absolute().parent
    backup.require(not destination.exists() and not destination.is_symlink() and
                   not any(parent.is_relative_to(path.resolve()) for path in [args.cut, args.chain, base]),
                   "Selecciona un espacio de recuperación nuevo fuera del respaldo y la cadena.")
    for name in MATERIAL:
        backup.require(backup.file_digest(base_file(base, name)) == manifest["entries"][name]["sha256"],
                       "La configuración o semilla recuperada de la base cambió.")
    with tempfile.TemporaryDirectory(prefix=".sab-storage-restore-", dir=parent) as temporary:
        folder = Path(temporary)
        ready = folder / "ready"
        ready.mkdir(mode=0o700)
        packed = folder / "delta.zip"
        size = receipt["plaintext_bytes"]
        backup.require(size <= shutil.disk_usage(folder).free, "Falta espacio para abrir el corte de archivos.")
        backup.decrypt_file(args, args.cut / "delta.gpg", packed, size)
        backup.require(packed.stat().st_size == size, "El tamaño del paquete descifrado cambió.")
        with zipfile.ZipFile(packed, "r") as bundle:
            entries, files, total = verified_delta(bundle, args, receipt, reference, manifest, limit)
            backup.require(total <= shutil.disk_usage(folder).free, "Falta espacio para reconstruir el árbol de archivos.")
            reassemble(bundle, entries, files, base, ready)
        replay = argparse.Namespace(**{**vars(args), "output": ready / "binlogs", "through": receipt["binlog"]["file"]})
        plan = binlogs.prepare(replay, stop=receipt["binlog"])
        backup.sync_directory(ready)
        backup.publish_directory(ready, destination)
        backup.sync_directory(parent)
    return {**plan, "cut_id": receipt["cut_id"], "stop_position": receipt["binlog"]["position"],
            "cut_receipt_sha256": args.cut_receipt_sha256, "recovered_files": len(entries) - sum(entry == DIR for entry in entries.values())}


def main():
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    modes = parser.add_subparsers(dest="mode", required=True)
    source = modes.add_parser("capture")
    for name in ("mysql", "mysql-options", "recipient"):
        source.add_argument("--" + name, required=True)
    for name in ("schema", "writer"):
        source.add_argument("--" + name, action="append", required=True)
    for name in ("staging", *TREES.values(), *MATERIAL.values()):
        source.add_argument("--" + name.replace("_", "-"), type=Path, required=True)
    recovery = modes.add_parser("prepare")
    recovery.add_argument("--cut", type=Path, required=True)
    recovery.add_argument("--chain", type=Path, required=True)
    recovery.add_argument("--cut-receipt-sha256", required=True)
    recovery.add_argument("--receipt-sha256", required=True)
    for mode in (source, recovery):
        for name in ("anchor", "base-manifest", "output", "keyring"):
            mode.add_argument("--" + name, type=Path, required=True)
        for name in ("signer", "installation"):
            mode.add_argument("--" + name, required=True)
        mode.add_argument("--max-mib", type=int, default=102400)
    args = parser.parse_args()
    try:
        backup.canonical_uuid(args.installation)
        backup.require(args.max_mib > 0, "Indica un límite positivo para el almacenamiento.")
        result = capture(args) if args.mode == "capture" else prepare(args)
        print(backup.canonical_json(result).decode())
        return 0
    except backup.BackupError as error:
        print(str(error), file=sys.stderr)
    except (OSError, ValueError, KeyError, TypeError, struct.error, zipfile.BadZipFile):
        print("El corte de archivos no se confirmó. Revisa el acceso, los metadatos y el espacio disponible.", file=sys.stderr)
    return 1


if __name__ == "__main__":
    sys.exit(main())
