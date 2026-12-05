#!/usr/bin/env python3
"""Archive closed MySQL 5.7 binlogs and prepare a verified recovery plan."""
import argparse
import contextlib
import datetime as dt
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import struct
import subprocess
import sys
import tempfile
import zlib

import server_backup as backup

FORMAT = "accounting.sab-binlog-segment.v1"
CHECKPOINT_FORMAT = "accounting.sab-binlog-checkpoint.v1"


def successor(filename):
    stem, index = backup.log_name(filename).rsplit(".", 1)
    return f"{stem}.{int(index) + 1:0{len(index)}d}"


def digest_value(value):
    return isinstance(value, str) and re.fullmatch(r"[0-9a-f]{64}", value)


def load_anchor(args):
    anchor, digest = backup.read_receipt(args, args.anchor)
    backup.require(anchor.get("format") == backup.ANCHOR_FORMAT and anchor.get("installation_id") == args.installation,
                   "El ancla pertenece a otra instalación.")
    backup.require(digest_value(anchor.get("manifest_sha256")), "El ancla no acredita el manifiesto de la base.")
    backup.canonical_uuid(anchor.get("backup_id"))
    coordinate = anchor.get("binlog")
    backup.require(isinstance(coordinate, dict) and set(coordinate) == {"file", "position", "prefix_sha256", "server_uuid"},
                   "El ancla no identifica una posición de origen.")
    backup.log_name(coordinate.get("file"))
    backup.canonical_uuid(coordinate.get("server_uuid"))
    backup.require(type(coordinate["position"]) is int and coordinate["position"] >= 4 and digest_value(coordinate["prefix_sha256"]),
                   "La huella de la posición base es inválida.")
    return anchor, digest


def shared_fields(anchor):
    return {"installation_id": anchor["installation_id"], "backup_id": anchor["backup_id"],
            "server_uuid": anchor["binlog"]["server_uuid"]}


def receipt_list(args, anchor, anchor_hash, through=None):
    backup.require(args.chain.is_dir() and not args.chain.is_symlink(), "Selecciona el directorio externo de la cadena.")
    root = anchor["binlog"]
    expected_file, previous = root["file"], anchor_hash
    wanted_offset, wanted_prefix = root["position"], root["prefix_sha256"]
    entries = []
    paths = sorted((p for p in args.chain.iterdir() if re.fullmatch(r"[A-Za-z0-9_-][A-Za-z0-9_.-]*\.[0-9]{6,10}", p.name)),
                   key=lambda p: (p.name.rsplit(".", 1)[0], int(p.suffix[1:])))
    for path in paths:
        backup.require(path.name == expected_file and path.is_dir() and not path.is_symlink(), "La cadena contiene un salto o una bifurcación.")
        receipt, digest = backup.read_receipt(args, path / "receipt.json")
        expected = {"format": FORMAT, **shared_fields(anchor), "file": expected_file, "previous": previous,
                    "start_position": wanted_offset, "prefix_sha256": wanted_prefix, "next_file": successor(expected_file)}
        backup.require(all(receipt.get(key) == value for key, value in expected.items()), "El recibo no continúa la cadena de respaldo.")
        backup.require(type(receipt.get("bytes")) is int and receipt["bytes"] > wanted_offset and
                       type(receipt.get("next_prefix_bytes")) is int and 23 <= receipt["next_prefix_bytes"] <= 65540 and
                       digest_value(receipt.get("next_prefix_sha256")) and digest_value(receipt.get("sha256")) and
                       digest_value(receipt.get("encrypted_sha256")), "El recibo del segmento es inválido.")
        encrypted = path / "segment.gpg"
        backup.require(encrypted.is_file() and not encrypted.is_symlink(), "Falta el archivo cifrado de un segmento confirmado.")
        entries.append((path, receipt, digest))
        expected_file, previous = receipt["next_file"], digest
        wanted_offset, wanted_prefix = receipt["next_prefix_bytes"], receipt["next_prefix_sha256"]
        if through == path.name:
            break
    return entries, (expected_file, previous, wanted_offset, wanted_prefix)


@contextlib.contextmanager
def exclusive_publish(directory, lock_name=".archive.lock"):
    backup.require(directory.is_dir() and not directory.is_symlink(), "Prepara el directorio externo de la cadena.")
    fd = os.open(directory / lock_name, os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, "rb") as handle:
        # A timer rerun must not overlap an earlier publish.
        fcntl.flock(handle, fcntl.LOCK_EX | fcntl.LOCK_NB)
        yield


def mysql_logs(args, rotate=False):
    params = ["docker", "exec", args.mysql, "mysql", "--defaults-extra-file=" + args.mysql_options,
              "--protocol=socket", "--batch", "--skip-column-names"]
    query = ("FLUSH BINARY LOGS; " if rotate else "") + (
        "SELECT @@server_uuid, @@log_bin_basename, @@binlog_checksum; SHOW MASTER STATUS; SHOW BINARY LOGS;")
    result = subprocess.run(params + ["-e", query], capture_output=True, check=False)
    backup.require(result.returncode == 0, "No se pudo leer ni rotar el inventario de MySQL.")
    rows = result.stdout.decode().splitlines()
    backup.require(len(rows) >= 3, "MySQL no devolvió un inventario completo de binlogs.")
    server, base, checksum = rows[0].split("\t")
    backup.require(checksum == "CRC32", "El archivador requiere binlogs MySQL 5.7 con checksum CRC32.")
    active = backup.log_name(rows[1].split("\t")[0])
    sizes = {}
    for row in rows[2:]:
        name, length = row.split("\t")
        name = backup.log_name(name)
        backup.require(name not in sizes, "El inventario de MySQL repite un binlog.")
        sizes[name] = int(length)
    backup.require(active in sizes, "El binlog activo cambió durante la consulta. Reintenta el inventario.")
    return server, base, active, sizes


def verify_event_crc(stream, header, length):
    backup.require(length >= 23, "El evento no contiene una huella CRC32.")
    remaining = length - 23
    checksum = zlib.crc32(header)
    while remaining:
        block = stream.read(min(backup.BLOCK, remaining))
        backup.require(block, "El segmento tiene un evento truncado.")
        checksum = zlib.crc32(block, checksum)
        remaining -= len(block)
    body = stream.read(4)
    backup.require(len(body) == 4 and int.from_bytes(body, "little") == checksum,
                   "El checksum de un evento del segmento no coincide.")


def binlog_structure(path, start, next_file, stop=None):
    limit = path.stat().st_size
    with path.open("rb") as stream:
        position = backup.fde_end(stream.read(23))
        stream.seek(position - 5)
        backup.require(stream.read(1) == b"\x01", "El encabezado del segmento requiere CRC32.")
        stream.seek(4)
        header = stream.read(19)
        # MySQL can clear the in-use flag after the header was written.
        verify_event_crc(stream, header[:17] + bytes([header[17] & ~1]) + header[18:], position - 4)
        last_type = None
        found = start in {4, position}
        found_stop = stop is None or stop in {4, position}
        while position < limit:
            stream.seek(position)
            header = stream.read(19)
            backup.require(len(header) == 19, "El segmento tiene un evento truncado.")
            _, kind, _, length, end, _ = struct.unpack("<IBIIIH", header)
            backup.require(length >= 23 and position + length <= limit and
                           (end == position + length or kind in {3, 4} and end == 0),
                           "El segmento contiene una posición de evento inválida.")
            verify_event_crc(stream, header, length)
            position += length
            found = found or position == start
            found_stop = found_stop or position == stop
            last_type = kind
            if kind == 4:
                backup.require(position == limit and length <= 1024, "La rotación no cierra el segmento.")
                stream.seek(position - length + 19)
                data = stream.read(length - 19)
                backup.require(struct.unpack_from("<Q", data)[0] == 4 and data[8:-4].decode() == next_file,
                               "La rotación enlaza con otro archivo.")
        backup.require(position == limit and last_type in {3, 4} and found and found_stop,
                       "El archivo no conserva un cierre y las posiciones verificables.")


def copy_closed(args, source, path, length):
    command = ["docker", "exec", args.mysql, "cat", source]
    with path.open("xb") as file, subprocess.Popen(command, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL) as process:
        try:
            remaining = length
            while remaining:
                data = process.stdout.read(min(backup.BLOCK, remaining))
                backup.require(data, "El binlog se purgó o truncó durante la captura.")
                file.write(data)
                remaining -= len(data)
            backup.require(not process.stdout.read(1) and process.wait() == 0, "El tamaño del binlog cambió durante la captura.")
        finally:
            if process.poll() is None:
                process.kill()


def encrypted_segment(args, stream, output):
    with stream.open("rb") as source, output.open("xb") as destination:
        result = subprocess.run(backup.encryption_command(args), stdin=source, stdout=destination, stderr=subprocess.DEVNULL, check=False)
        backup.require(result.returncode == 0, "No se confirmó el cifrado del segmento.")
        destination.flush()
        os.fsync(destination.fileno())


def verify_boundary(path, start, stop):
    backup.require(type(stop["position"]) is int and start <= stop["position"] < path.stat().st_size,
                   "El corte queda fuera del segmento.")
    with path.open("rb") as stream:
        backup.require(backup.digest_log_prefix(stream, stop["position"]) == stop["prefix_sha256"],
                       "El segmento no contiene la huella del corte de archivos.")
    return stop["position"]


def publish_one(args, anchor, wanted, mysql_path, size, cut=None):
    filename, previous, offset, prefix = wanted
    limit = args.max_mib * backup.BLOCK
    backup.require(size > offset and size <= limit, "El binlog cerrado excede su límite o no contiene la coordenada.")
    path = backup.log_path(mysql_path, filename)
    next_file = successor(filename)
    next_path = backup.log_path(mysql_path, next_file)
    command = ["docker", "exec", args.mysql, "head", "-c", "23", next_path]
    next_offset = backup.fde_end(backup.docker(command[1:]))
    next_prefix = backup.mysql_log_prefix(args.mysql, next_path, next_offset)
    with tempfile.TemporaryDirectory(prefix="sab-binlog-", dir=args.staging) as staging, \
         tempfile.TemporaryDirectory(prefix=".sab-publish-", dir=args.chain) as publication:
        local = Path(staging) / filename
        copy_closed(args, path, local, size)
        with local.open("rb") as stream:
            backup.require(backup.digest_log_prefix(stream, offset) == prefix, "El binlog no conserva la huella de la posición anterior.")
        # MySQL 5.7 can short-read large row events from stdin. Decode the
        # closed source file and check each captured event's CRC separately.
        check = subprocess.run(["docker", "exec", args.mysql, "mysqlbinlog", "--verify-binlog-checksum", path],
                               stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, check=False)
        backup.require(check.returncode == 0, "El cliente MySQL rechazó el checksum del segmento.")
        stop = verify_boundary(local, offset, cut) if cut is not None else None
        binlog_structure(local, offset, next_file, stop)
        observed, base, active, sizes = mysql_logs(args)
        backup.require(observed == anchor["binlog"]["server_uuid"] and base == mysql_path and sizes.get(filename) == size and active != filename and
                       backup.mysql_log_prefix(args.mysql, next_path, next_offset) == next_prefix,
                       "El inventario cambió durante la publicación del segmento.")
        parent = Path(publication) / "ready"
        parent.mkdir(mode=0o700)
        encrypted = parent / "segment.gpg"
        encrypted_segment(args, local, encrypted)
        receipt = {"format": FORMAT, **shared_fields(anchor), "file": filename, "previous": previous, "bytes": size,
                   "sha256": backup.file_digest(local), "encrypted_sha256": backup.file_digest(encrypted),
                   "start_position": offset, "prefix_sha256": prefix, "next_file": next_file,
                   "next_prefix_bytes": next_offset, "next_prefix_sha256": next_prefix,
                   "archived_at": dt.datetime.now(dt.timezone.utc).isoformat()}
        if cut is not None:
            receipt["storage_boundary"] = cut
        envelope = backup.receipt_bytes(args, receipt)
        with (parent / "receipt.json").open("xb") as output:
            output.write(envelope)
            output.flush()
            os.fsync(output.fileno())
        backup.sync_directory(parent)
        backup.publish_directory(parent, args.chain / filename)
        backup.sync_directory(args.chain)
        return (next_file, hashlib.sha256(envelope).hexdigest(), next_offset, next_prefix)


def acknowledge(entries, file, digest):
    if file is None and digest is None:
        return
    backup.require(file is not None and digest_value(digest) and any(
        p.name == file and receipt_hash == digest for p, _, receipt_hash in entries
    ), "El punto externo requerido falta o no coincide con la cadena.")


def checkpoint_parent(args):
    if args.checkpoint is None:
        backup.require(not args.initialize_checkpoint, "Indica dónde conservar el punto externo inicial.")
        return None
    parent = backup.require_destination_parent(args.checkpoint.absolute())
    modes = parent.stat()
    backup.require(not parent.is_relative_to(args.chain.resolve()) and not parent.is_relative_to(args.staging.resolve()) and
                   modes.st_uid == os.getuid() and not modes.st_mode & 0o077,
                   "El punto externo debe estar en un directorio privado fuera de la cadena y la captura.")
    return parent


def external_checkpoint(args, anchor, anchor_hash, entries):
    if args.checkpoint is None:
        return None
    path = args.checkpoint.absolute()
    reference = {"format": CHECKPOINT_FORMAT, **shared_fields(anchor), "anchor_sha256": anchor_hash}
    if path.exists() or path.is_symlink():
        with backup.open_source(path) as (stream, info):
            backup.require(info.st_size <= backup.BLOCK and not info.st_mode & 0o077, "El punto externo no es un archivo privado válido.")
            saved = backup.read_json(stream.read())
        backup.require(set(saved) == set(reference) | {"file", "receipt_sha256"} and
                       all(saved.get(key) == value for key, value in reference.items()), "El punto externo corresponde a otra época de respaldo.")
        acknowledge(entries, saved["file"], saved["receipt_sha256"])
    else:
        backup.require(args.initialize_checkpoint, "Falta el punto externo. Inicialízalo expresamente al crear una cadena.")
    return reference


def preserve_checkpoint(path, reference, file, digest):
    if reference is None:
        return
    fd, tmp = tempfile.mkstemp(prefix=".sab-cursor-", dir=path.parent)
    try:
        with os.fdopen(fd, "w") as stream:
            json.dump({**reference, "file": file, "receipt_sha256": digest}, stream)
            stream.write("\n")
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(tmp, path)
        backup.sync_directory(path.parent)
    finally:
        Path(tmp).unlink(missing_ok=True)


def private_staging(args):
    backup.require(args.staging.is_dir() and not args.staging.is_symlink() and args.staging.stat().st_uid == os.getuid() and
                   not args.staging.stat().st_mode & 0o077 and not args.staging.resolve().is_relative_to(args.chain.resolve()),
                   "Prepara un directorio privado para datos temporales fuera de la cadena.")


def archive(args, *, cut=None):
    backup.require(re.fullmatch(r"[A-Za-z0-9_][A-Za-z0-9_.-]*", args.mysql) and args.mysql_options.startswith("/"),
                   "Indica el contenedor y el archivo privado de opciones.")
    private_staging(args)
    cursor = checkpoint_parent(args)
    cursor_lock = contextlib.nullcontext() if cursor is None else exclusive_publish(cursor, "." + args.checkpoint.name + ".lock")
    with exclusive_publish(args.chain), cursor_lock:
        anchor, digest = load_anchor(args)
        if cut is not None:
            backup.require(cut["server_uuid"] == anchor["binlog"]["server_uuid"], "El corte pertenece a otro servidor de MySQL.")
        entries, wanted = receipt_list(args, anchor, digest)
        acknowledge(entries, args.at_least_file, args.at_least_receipt)
        checkpoint = external_checkpoint(args, anchor, digest, entries)
        if entries:
            path, head, _ = entries[-1]
            backup.require(backup.file_digest(path / "segment.gpg") == head["encrypted_sha256"], "El último segmento archivado cambió.")
        server, base, active, sizes = mysql_logs(args)
        backup.require(server == anchor["binlog"]["server_uuid"], "El MySQL actual no coincide con el ancla.")
        expected, _, offset, prefix = wanted
        candidate = backup.log_path(base, expected)
        backup.require(expected in sizes and offset <= min(sizes[expected], args.max_mib * backup.BLOCK) and
                       backup.mysql_log_prefix(args.mysql, candidate, offset) == prefix,
                       "Falta el primer archivo pendiente o se reinició el historial de binlogs.")
        if args.rotate:
            server, base, active, sizes = mysql_logs(args, rotate=True)
            backup.require(server == anchor["binlog"]["server_uuid"], "El origen cambió al rotar los binlogs.")
        published = 0
        final_name, final_hash = (entries[-1][0].name, entries[-1][2]) if entries else (None, None)
        while wanted[0] != active:
            name = wanted[0]
            backup.require(name in sizes, "Falta un segmento cerrado. Conserva los binlogs y revisa el ancla.")
            boundary = cut if cut is not None and name == cut["file"] else None
            wanted = publish_one(args, anchor, wanted, base, sizes[name], boundary)
            final_name, final_hash = name, wanted[1]
            published += 1
        preserve_checkpoint(args.checkpoint, checkpoint, final_name, final_hash)
    return {"backup_id": anchor["backup_id"], "segments_published": published, "file": final_name,
            "receipt_sha256": final_hash, "active_file_observed": active}


def verified_base(args, anchor, *, require_sql=True):
    with backup.open_source(args.base_manifest) as (stream, info):
        backup.require(info.st_size <= backup.MAX_MANIFEST, "El manifiesto base excede su límite.")
        manifest = backup.read_json(stream.read())
    backup.require(manifest.get("format") == backup.FORMAT and manifest.get("backup_id") == anchor["backup_id"] and
                   manifest.get("snapshot", {}).get("installation_id") == args.installation and
                   manifest.get("snapshot", {}).get("binlog") == anchor["binlog"] and
                   hashlib.sha256(backup.canonical_json(manifest)).hexdigest() == anchor["manifest_sha256"],
                   "El manifiesto de la base verificada no corresponde al ancla externa.")
    if require_sql:
        sql = args.base_manifest.parent / "database/sab.sql"
        backup.require(backup.file_digest(sql) == manifest["entries"]["database/sab.sql"]["sha256"],
                       "El SQL de la base recuperada cambió después de verificarse.")
    return manifest


def prepare(args, *, stop=None):
    anchor, digest = load_anchor(args)
    verified_base(args, anchor)
    through = backup.log_name(args.through)
    if stop is not None:
        backup.require(stop["file"] == through and stop["server_uuid"] == anchor["binlog"]["server_uuid"] and
                       type(stop["position"]) is int and digest_value(stop["prefix_sha256"]),
                       "El corte de archivos pertenece a otra cadena o segmento.")
    entries, _ = receipt_list(args, anchor, digest, through=through)
    backup.require(entries and entries[-1][0].name == through, "La cadena no llega al punto de recuperación elegido.")
    acknowledge(entries, through, args.receipt_sha256)
    destination = args.output.absolute()
    parent = backup.require_destination_parent(destination)
    backup.require(not destination.exists() and not destination.is_symlink() and not parent.is_relative_to(args.chain.resolve()),
                   "Selecciona un directorio de recuperación nuevo fuera de la cadena.")
    total = sum(receipt["bytes"] for _, receipt, _ in entries)
    backup.require(total <= args.max_mib * backup.BLOCK and total <= shutil.disk_usage(parent).free, "Falta espacio para preparar los segmentos verificados.")
    with tempfile.TemporaryDirectory(prefix=".sab-binlog-restore-", dir=parent) as folder:
        ready = Path(folder) / "ready"
        ready.mkdir(mode=0o700)
        logs = []
        for path, receipt, receipt_hash in entries:
            encrypted = path / "segment.gpg"
            backup.require(backup.file_digest(encrypted) == receipt["encrypted_sha256"], "Cambió un segmento cifrado.")
            clear = ready / path.name
            backup.decrypt_file(args, encrypted, clear, receipt["bytes"])
            backup.require(clear.stat().st_size == receipt["bytes"] and backup.file_digest(clear) == receipt["sha256"], "El segmento descifrado discrepa del recibo.")
            stop_position = verify_boundary(clear, receipt["start_position"], stop) if stop is not None and path.name == through else None
            with clear.open("rb") as stream:
                backup.require(backup.digest_log_prefix(stream, receipt["start_position"]) == receipt["prefix_sha256"], "La posición inicial discrepa del recibo.")
                os.fsync(stream.fileno())
            binlog_structure(clear, receipt["start_position"], receipt["next_file"], stop_position)
            data = {"file": path.name, "bytes": receipt["bytes"], "sha256": receipt["sha256"], "receipt_sha256": receipt_hash}
            if stop_position is not None:
                # The output itself excludes subsequent events, even if the
                # operator passes the entire prepared last file to mysqlbinlog.
                with clear.open("r+b") as stream:
                    stream.truncate(stop_position)
                    os.fsync(stream.fileno())
                data.update(archive_bytes=receipt["bytes"], archive_sha256=receipt["sha256"],
                            bytes=stop_position, sha256=backup.file_digest(clear))
                data["stop_position"] = stop_position
            logs.append(data)
        plan = {"format": "accounting.sab-binlog-recovery-plan.v1", **shared_fields(anchor),
                "start_position": anchor["binlog"]["position"], "segments": logs}
        if stop is not None:
            plan["stop"] = stop
        with (ready / "plan.json").open("xb") as output:
            output.write((json.dumps(plan, indent=2) + "\n").encode())
            output.flush()
            os.fsync(output.fileno())
        backup.sync_directory(ready)
        backup.publish_directory(ready, destination)
        backup.sync_directory(parent)
    return {"backup_id": anchor["backup_id"], "through": through, "segments_verified": len(entries), "start_position": plan["start_position"]}


def main():
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    modes = parser.add_subparsers(dest="mode", required=True)
    source = modes.add_parser("archive")
    for name in ("mysql", "mysql-options", "recipient"):
        source.add_argument("--" + name, required=True)
    source.add_argument("--staging", type=Path, required=True)
    source.add_argument("--rotate", action="store_true")
    source.add_argument("--at-least-file")
    source.add_argument("--at-least-receipt")
    source.add_argument("--checkpoint", type=Path)
    source.add_argument("--initialize-checkpoint", action="store_true")
    recovery = modes.add_parser("prepare")
    recovery.add_argument("--base-manifest", type=Path, required=True)
    recovery.add_argument("--through", required=True)
    recovery.add_argument("--receipt-sha256", required=True)
    recovery.add_argument("--output", type=Path, required=True)
    for mode in (source, recovery):
        for name in ("anchor", "chain", "keyring"):
            mode.add_argument("--" + name, type=Path, required=True)
        for name in ("signer", "installation"):
            mode.add_argument("--" + name, required=True)
        mode.add_argument("--max-mib", type=int, default=102400)
    args = parser.parse_args()
    try:
        backup.canonical_uuid(args.installation)
        backup.require(args.max_mib > 0, "Indica un límite positivo para los segmentos.")
        result = archive(args) if args.mode == "archive" else prepare(args)
        print(json.dumps(result, ensure_ascii=False))
        return 0
    except backup.BackupError as error:
        print(str(error), file=sys.stderr)
    except (OSError, ValueError, struct.error):
        print("La operación de binlogs no se confirmó. Revisa el destino, el inventario y el llavero.", file=sys.stderr)
    return 1


if __name__ == "__main__":
    sys.exit(main())
