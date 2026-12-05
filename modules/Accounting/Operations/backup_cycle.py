#!/usr/bin/env python3
"""Coordinate a recoverable SAB storage and binlog cut inside a maintenance window."""
import argparse
import datetime as dt
import fcntl
import json
import os
from pathlib import Path
import struct
import sys
import tempfile
import uuid
import zipfile

import binlog_archive as binlogs
import server_backup as backup
import storage_archive as storage

FORMAT = "accounting.sab-backup-cycle.v1"
BOUNDARY_FORMAT = "accounting.sab-backup-boundary.v1"
PATHS = {"anchor", "base_archive", "base_manifest", "chain", "checkpoint", "configuration", "cuts", "keyring",
         "private_files", "public_uploads", "staging", "state", "tenant_files", "workspace_seed"}
STRINGS = {"installation", "mysql", "mysql_options", "recipient", "signer"}
LISTS = {"schema", "writer"}
NUMBERS = {"max_age_seconds", "max_mib"}


def read_private(path):
    with backup.open_source(path) as (stream, info):
        backup.require(info.st_uid == os.getuid() and not info.st_mode & 0o077 and
                       info.st_size <= backup.BLOCK, "El archivo operativo debe ser privado y pertenecer al operador.")
        return backup.read_json(stream.read())


def load_profile(path):
    data = read_private(path)
    backup.require(set(data) == PATHS | STRINGS | LISTS | NUMBERS, "La configuración del ciclo está incompleta o contiene opciones desconocidas.")
    backup.require(all(isinstance(data[key], str) and data[key] for key in PATHS | STRINGS) and
                   all(type(data[key]) is int and data[key] > 0 for key in NUMBERS) and
                   all(isinstance(data[key], list) and data[key] and
                       all(isinstance(item, str) and item for item in data[key]) for key in LISTS),
                   "Los valores de la configuración del ciclo no son válidos.")
    for key in PATHS:
        data[key] = Path(data[key])
        backup.require(data[key].is_absolute(), "Usa rutas absolutas en la configuración.")
    backup.canonical_uuid(data["installation"])
    return argparse.Namespace(**data, rotate=True, at_least_file=None, at_least_receipt=None, initialize_checkpoint=False)


def isolation(args):
    parent = backup.require_destination_parent(args.state)
    checkpoint_parent = binlogs.checkpoint_parent(args)
    for folder in [parent, checkpoint_parent]:
        info = folder.stat()
        backup.require(info.st_uid == os.getuid() and not info.st_mode & 0o077 and
                       not any(folder.is_relative_to(tree.resolve()) for tree in
                               [args.chain, args.cuts, args.staging, args.tenant_files, args.private_files, args.public_uploads]),
                       "Conserva los registros externos en directorios privados separados de la captura, los archivos y la cadena.")
    backup.require(args.state.resolve() != args.checkpoint.resolve() and args.cuts.is_dir() and not args.cuts.is_symlink() and
                   not args.cuts.resolve().is_relative_to(args.chain.resolve()) and not args.chain.resolve().is_relative_to(args.cuts.resolve()),
                   "Los cortes, la cadena y sus registros requieren destinos distintos.")
    return parent


def reference(anchor, digest):
    return {"format": FORMAT, **storage.cut_reference(anchor, digest)}


def verify_base_archive(args, anchor):
    expected = anchor.get("encrypted_sha256")
    backup.require(binlogs.digest_value(expected), "El ancla necesita la huella firmada de la base cifrada.")
    backup.require(backup.file_digest(args.base_archive) == expected, "La base cifrada cambió desde la firma de su ancla.")


def load_state(args, origin):
    state = read_private(args.state)
    backup.require(set(state) == set(origin) | {"latest", "pending"} and all(state[key] == value for key, value in origin.items()),
                   "El registro externo del ciclo corresponde a otra instalación o copia base.")
    if state["pending"] is not None:
        backup.canonical_uuid(state["pending"])
    latest = state["latest"]
    if latest is not None:
        backup.require(isinstance(latest, dict) and set(latest) == {"cut_id", "cut_receipt_sha256", "segment_receipt_sha256"} and
                       all(binlogs.digest_value(latest[key]) for key in ("cut_receipt_sha256", "segment_receipt_sha256")),
                       "El último corte del registro externo no es válido.")
        backup.canonical_uuid(latest["cut_id"])
        backup.require(latest["cut_id"] != state["pending"], "La intención externa coincide con un corte ya confirmado.")
    return state


def save_state(path, state):
    fd, name = tempfile.mkstemp(prefix=".sab-cycle-", dir=path.parent)
    try:
        with os.fdopen(fd, "wb") as output:
            output.write(backup.canonical_json(state) + b"\n")
            output.flush()
            os.fsync(output.fileno())
        os.replace(name, path)
        backup.sync_directory(path.parent)
    finally:
        Path(name).unlink(missing_ok=True)


def archive_state(args, anchor, digest, *, initializing=False, at_least=None, confirmed=None):
    parent = binlogs.checkpoint_parent(args)
    with binlogs.exclusive_publish(args.chain), binlogs.exclusive_publish(parent, "." + args.checkpoint.name + ".lock"):
        entries, _ = binlogs.receipt_list(args, anchor, digest)
        if initializing and not os.path.lexists(args.checkpoint):
            backup.require(not entries, "Conserva el registro externo vigente de la cadena antes de iniciar el ciclo.")
            initial = argparse.Namespace(**{**vars(args), "initialize_checkpoint": True})
            checkpoint = binlogs.external_checkpoint(initial, anchor, digest, entries)
            binlogs.preserve_checkpoint(args.checkpoint, checkpoint, None, None)
        else:
            checkpoint = binlogs.external_checkpoint(args, anchor, digest, entries)
            if at_least is not None or confirmed is not None:
                name, signed = at_least if at_least is not None else confirmed
                binlogs.acknowledge(entries, name, signed)
                saved = read_private(args.checkpoint)
                names = {path.name: index for index, (path, _, _) in enumerate(entries)}
                advanced = saved["file"] is not None and names[saved["file"]] >= names[name]
                if at_least is not None:
                    backup.require(advanced, "El registro externo del binlog retrocede respecto del corte confirmado.")
                elif not advanced:
                    binlogs.preserve_checkpoint(args.checkpoint, checkpoint, name, signed)


def initialize(args, anchor, digest, origin):
    backup.require(not os.path.lexists(args.state) and not any(args.cuts.iterdir()), "Inicializa con un registro nuevo y un directorio de cortes vacío.")
    binlogs.verified_base(args, anchor, require_sql=False)
    archive_state(args, anchor, digest, initializing=True)
    save_state(args.state, {**origin, "latest": None, "pending": None})
    return {"status": "initialized", "backup_id": anchor["backup_id"]}


def read_cut(args, anchor, digest, cut_id, expected=None):
    target = args.cuts / cut_id
    backup.require(target.is_dir() and not target.is_symlink(), "Falta un corte registrado.")
    if expected is None:
        expected = backup.file_digest(target / "receipt.json")
    options = argparse.Namespace(**{**vars(args), "cut": target, "cut_receipt_sha256": expected})
    receipt, _ = storage.verified_cut(options, anchor, digest, args.max_mib * backup.BLOCK)
    backup.require(receipt["cut_id"] == cut_id, "El directorio y el identificador del corte discrepan.")
    captured_at(receipt)
    return receipt, expected


def captured_at(receipt):
    stamp = receipt.get("captured_at")
    backup.require(isinstance(stamp, str) and stamp.endswith("Z"), "El corte requiere una fecha UTC firmada.")
    return dt.datetime.fromisoformat(stamp.replace("Z", "+00:00"))


def certify_boundary(args, anchor, digest, receipt, cut_hash, segment, segment_hash, *, allow_create):
    path = args.cuts / receipt["cut_id"] / "boundary.json"
    boundary = receipt["binlog"]
    expected = {"format": BOUNDARY_FORMAT, **storage.cut_reference(anchor, digest), "cut_id": receipt["cut_id"],
                "cut_receipt_sha256": cut_hash, "segment_receipt_sha256": segment_hash, "binlog": boundary}
    if os.path.lexists(path):
        proof, _ = backup.read_receipt(args, path)
        backup.require(proof == expected, "La prueba del límite del segmento no corresponde al corte.")
        return
    backup.require(allow_create, "El recibo del segmento carece de prueba del límite exacto del corte.")
    server, log_base, active, sizes = binlogs.mysql_logs(args)
    name = boundary["file"]
    backup.require(server == boundary["server_uuid"] and name != active and sizes.get(name) == segment["bytes"],
                   "Conserva el binlog original del corte para acreditar el segmento archivado por otro proceso.")
    binlogs.private_staging(args)
    with tempfile.TemporaryDirectory(prefix="sab-cycle-boundary-", dir=args.staging) as temporary:
        raw = Path(temporary) / name
        binlogs.copy_closed(args, backup.log_path(log_base, name), raw, segment["bytes"])
        backup.require(backup.file_digest(raw) == segment["sha256"], "El binlog original discrepa del archivo certificado.")
        offset = binlogs.verify_boundary(raw, segment["start_position"], boundary)
        binlogs.binlog_structure(raw, segment["start_position"], segment["next_file"], offset)
    backup.write_anchor(path, backup.receipt_bytes(args, expected))


def verified_chain(args, anchor, digest, receipt, expected=None, *, cut_hash=None, allow_create=False):
    boundary = receipt["binlog"]
    entries, _ = binlogs.receipt_list(args, anchor, digest, through=boundary["file"])
    backup.require(entries and entries[-1][0].name == boundary["file"], "La cadena todavía no contiene el segmento del corte.")
    _, last, last_digest = entries[-1]
    if expected is not None:
        binlogs.acknowledge(entries, boundary["file"], expected)
    for path, segment, _ in entries:
        backup.require(backup.file_digest(path / "segment.gpg") == segment["encrypted_sha256"],
                       "Cambió un segmento necesario para recuperar el corte.")
    if last.get("storage_boundary") != boundary:
        backup.require(cut_hash is not None, "El recibo del segmento carece de prueba del límite exacto del corte.")
        certify_boundary(args, anchor, digest, receipt, cut_hash, last, last_digest, allow_create=allow_create)
    return last_digest


def latest_cut(args, anchor, digest, state):
    latest = state["latest"]
    if latest is None:
        return None
    receipt, _ = read_cut(args, anchor, digest, latest["cut_id"], latest["cut_receipt_sha256"])
    verified_chain(args, anchor, digest, receipt, latest["segment_receipt_sha256"], cut_hash=latest["cut_receipt_sha256"])
    return {**latest, "binlog": receipt["binlog"], "captured_at": receipt["captured_at"]}


def position_of(cut):
    coordinate = cut["binlog"]
    return int(coordinate["file"].rsplit(".", 1)[1]), coordinate["position"]


def segment_control(cut):
    return (cut["binlog"]["file"], cut["segment_receipt_sha256"]) if cut else None


def run(args, anchor, digest, state):
    previous = latest_cut(args, anchor, digest, state)
    archive_state(args, anchor, digest, at_least=segment_control(previous))
    cut_id = state["pending"]
    if cut_id is None:
        cut_id = str(uuid.uuid4())
        state = {**state, "pending": cut_id}
        save_state(args.state, state)
    output = args.cuts / cut_id
    resumed = os.path.lexists(output)
    if not resumed:
        storage.capture(argparse.Namespace(**{**vars(args), "output": output, "cut_id": cut_id}))
    receipt, receipt_digest = read_cut(args, anchor, digest, cut_id)
    now = dt.datetime.now(dt.timezone.utc)
    backup.require(captured_at(receipt) <= now and (previous is None or
                   (position_of(receipt) > position_of(previous) and captured_at(receipt) >= captured_at(previous))),
                   "El corte pendiente retrocede respecto del último confirmado o tiene una fecha futura.")
    segment_path = args.chain / receipt["binlog"]["file"]
    if not os.path.lexists(segment_path):
        binlogs.archive(args, cut=receipt["binlog"])
    segment_digest = verified_chain(args, anchor, digest, receipt, cut_hash=receipt_digest, allow_create=True)
    archive_state(args, anchor, digest, confirmed=(receipt["binlog"]["file"], segment_digest))
    latest = {"cut_id": cut_id, "cut_receipt_sha256": receipt_digest, "segment_receipt_sha256": segment_digest}
    save_state(args.state, {**state, "latest": latest, "pending": None})
    return {"status": "confirmed", **latest, "resumed": resumed, "binlog": receipt["binlog"], "captured_at": receipt["captured_at"]}


def status(args, anchor, digest, state, *, now=None):
    latest = latest_cut(args, anchor, digest, state)
    archive_state(args, anchor, digest, at_least=segment_control(latest))
    now = now if now is not None else dt.datetime.now(dt.timezone.utc)
    age = (now - captured_at(latest)).total_seconds() if latest else None
    backup.require(age is None or age >= 0, "El reloj local precede al último corte confirmado.")
    fresh = age is not None and age <= args.max_age_seconds
    if state["pending"] is not None:
        condition = "pending"
    elif latest is None:
        condition = "never_confirmed"
    else:
        condition = "healthy" if fresh else "overdue"
    return {"status": condition, "latest": latest, "pending_cut_id": state["pending"],
            "age_seconds": int(age) if age is not None else None, "max_age_seconds": args.max_age_seconds, "within_age_limit": fresh}


def main():
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=("initialize", "run", "status"))
    parser.add_argument("--config", type=Path, required=True)
    options = parser.parse_args()
    try:
        args = load_profile(options.config)
        parent = isolation(args)
        with binlogs.exclusive_publish(parent, "." + args.state.name + ".cycle.lock"):
            anchor, digest = binlogs.load_anchor(args)
            verify_base_archive(args, anchor)
            origin = reference(anchor, digest)
            if options.action == "initialize":
                result = initialize(args, anchor, digest, origin)
            else:
                state = load_state(args, origin)
                result = run(args, anchor, digest, state) if options.action == "run" else status(args, anchor, digest, state)
        print(json.dumps(result, ensure_ascii=False))
        return 0 if result["status"] in {"initialized", "confirmed", "healthy"} else 1
    except BlockingIOError:
        print("Ya hay una operación de respaldo en curso.", file=sys.stderr)
    except backup.BackupError as error:
        print(str(error), file=sys.stderr)
    except (OSError, ValueError, KeyError, TypeError, struct.error, zipfile.BadZipFile):
        print("El ciclo de respaldo no se confirmó. Revisa los recibos, el registro externo y el acceso.", file=sys.stderr)
    return 1


if __name__ == "__main__":
    sys.exit(main())
