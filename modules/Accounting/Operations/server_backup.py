#!/usr/bin/env python3
"""Package and verify a coordinated SAB server snapshot with GnuPG."""
import argparse
import base64
import contextlib
import ctypes
import datetime as dt
import hashlib
import io
import json
import os
from pathlib import Path, PurePosixPath
import re
import selectors
import struct
import shutil
import stat
import subprocess
import sys
import tarfile
import tempfile
import uuid
import zipfile

FORMAT = "accounting.sab-server-backup.v1"
SNAPSHOT_FORMAT = "accounting.sab-server-snapshot.v1"
POSTGRES_SNAPSHOT_FORMAT = "accounting.sab-postgresql-snapshot.v1"
ROOTS = {"capture.json", "database", "configuration", "recovery", "storage"}
REQUIRED = {
    "capture.json": "file",
    "database/sab.sql": "file",
    "configuration/sab.env": "file",
    "recovery/workspace-ed25519.seed": "file",
    "storage/tenants": "directory",
    "storage/accounting/private": "directory",
    "storage/uploads": "directory",
}
POSTGRES_REQUIRED = {
    "capture.json": "file",
    "database/sab.zip": "file",
    "configuration/sab.env": "file",
    "recovery/workspace-ed25519.seed": "file",
}
MAX_ENTRIES = 250_000
MAX_MANIFEST = 32 * 1024 * 1024
BLOCK = 1024 * 1024
ANCHOR_FORMAT = "accounting.sab-binlog-anchor.v1"


class BackupError(Exception):
    pass


def require(condition, message):
    if not condition:
        raise BackupError(message)


def fingerprint(value):
    require(re.fullmatch(r"[0-9A-Fa-f]{40}|[0-9A-Fa-f]{64}", value), "Indica una huella GPG completa.")
    return value.upper()


def canonical_uuid(value):
    require(isinstance(value, str) and str(uuid.UUID(value)) == value, "UUID de instalación inválido.")
    return value


def private_keyring(path):
    if path.is_symlink() or not path.is_dir():
        raise BackupError("El llavero de respaldo debe ser un directorio privado.")
    data = path.stat()
    require(data.st_uid == os.getuid() and not data.st_mode & 0o077, "El llavero de respaldo debe pertenecer al operador y tener permisos 0700.")
    return [
        "gpg", "--no-options", "--homedir", str(path.resolve()), "--batch", "--no-tty",
        "--no-auto-key-retrieve", "--no-auto-key-import", "--no-encrypt-to",
    ]


def logical_name(name):
    require(isinstance(name, str) and 0 < len(name) <= 4096 and not re.search(r"[\\\x00-\x1f\x7f]", name),
            "Ruta de respaldo inválida.")
    parts = name.split("/")
    require(not any(part in {"", ".", ".."} for part in parts) and parts[0] in ROOTS, "Ruta fuera del contrato de respaldo.")
    # The monotonic native publication checkpoint is managed independently.
    require(not (parts[:2] == ["storage", "accounting"] and len(parts) > 2 and parts[2] != "private") and
            not (parts[0] == "recovery" and any(p in {"native-publication", "checkpoints"} for p in parts[1:])),
            "El checkpoint de publicación debe conservarse fuera de esta copia.")
    return PurePosixPath(name)


def read_json(data):
    def unique(pairs):
        object_ = dict(pairs)
        require(len(object_) == len(pairs), "Hay campos JSON duplicados en el respaldo.")
        return object_

    value = json.loads(data, object_pairs_hook=unique)
    require(isinstance(value, dict), "El respaldo requiere metadatos JSON válidos.")
    return value


def snapshot(data, installation, *, postgres=False):
    value = read_json(data)
    expected_format = POSTGRES_SNAPSHOT_FORMAT if postgres else SNAPSHOT_FORMAT
    require(value.get("format") == expected_format and value.get("installation_id") == installation, "La captura corresponde a otra instalación.")
    captured = value.get("captured_at")
    require(isinstance(captured, str) and captured.endswith("Z"), "La captura necesita una fecha UTC.")
    dt.datetime.fromisoformat(captured.replace("Z", "+00:00"))
    if postgres:
        require(set(value) == {"format", "installation_id", "captured_at"},
                "La captura PostgreSQL contiene metadatos fuera del contrato.")
        return value
    names = value.get("schemas")
    require(isinstance(names, list) and len(names) >= 2 and all(isinstance(name, str) and re.fullmatch(r"[A-Za-z0-9_]{1,64}", name) for name in names)
            and len(set(names)) == len(names), "Indica el registro de SAB y los esquemas de tenant respaldados.")
    if value.get("binlog") is not None:
        coordinate = value["binlog"]
        require(isinstance(coordinate, dict) and set(coordinate) in ({"file", "position"}, {"file", "position", "server_uuid", "prefix_sha256"})
                and isinstance(coordinate["file"], str) and re.fullmatch(r"[A-Za-z0-9_.-]+\.[0-9]{6,}", coordinate["file"])
                and type(coordinate["position"]) is int and coordinate["position"] >= 4, "Coordenada binlog inválida.")
        if "server_uuid" in coordinate:
            canonical_uuid(coordinate["server_uuid"])
            require(isinstance(coordinate["prefix_sha256"], str) and re.fullmatch(r"[a-f0-9]{64}", coordinate["prefix_sha256"]),
                    "La coordenada de base carece de huella válida.")
    require(set(value) <= {"format", "installation_id", "captured_at", "schemas", "binlog", "coordination"}, "La captura contiene metadatos fuera del contrato.")
    if "coordination" in value:
        controls = value["coordination"]
        require(isinstance(controls, dict) and controls.get("sql_global_read_lock") is True and
                type(controls.get("declared_writers_stopped")) is int and controls["declared_writers_stopped"] > 0 and
                set(controls) == {"sql_global_read_lock", "declared_writers_stopped"}, "Coordinación de captura inválida.")
    return value


@contextlib.contextmanager
def open_source(path):
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, "rb") as stream:
        before = os.fstat(stream.fileno())
        require(stat.S_ISREG(before.st_mode) and before.st_nlink == 1, "La captura contiene una entrada que no es un archivo independiente.")
        yield stream, before
        after = os.fstat(stream.fileno())
        require(identity(before) == identity(after), "La captura cambió durante la copia.")


def identity(info):
    return info.st_dev, info.st_ino, info.st_mode, info.st_nlink, info.st_size, info.st_mtime_ns, info.st_ctime_ns


def inventory(source, required=REQUIRED):
    require(source.is_dir() and not source.is_symlink(), "Selecciona un directorio de captura independiente.")
    found = {}

    def visit(folder):
        for path in sorted(folder.iterdir()):
            name = str(path.relative_to(source))
            logical_name(name)
            require(len(found) < MAX_ENTRIES, "La captura excede el límite de entradas.")
            info = path.lstat()
            require(stat.S_ISDIR(info.st_mode) or stat.S_ISREG(info.st_mode) and info.st_nlink == 1,
                    "La captura contiene enlaces o archivos especiales.")
            found[name] = identity(info)
            if stat.S_ISDIR(info.st_mode):
                visit(path)

    visit(source)
    for name, kind in required.items():
        info = found.get(name)
        require(info is not None and (stat.S_ISDIR(info[2]) if kind == "directory" else stat.S_ISREG(info[2]) and info[4] > 0),
                "La captura carece de base, configuración, material de recuperación o almacenamiento privado.")
    return found


class HashingReader:
    def __init__(self, stream):
        self.stream = stream
        self.digest = hashlib.sha256()

    def read(self, count):
        data = self.stream.read(count)
        self.digest.update(data)
        return data


def validate_postgres_package(path):
    with open_source(path) as (stream, _), zipfile.ZipFile(stream) as archive:
        with archive.open("manifest.json") as content:
            data = content.read(MAX_MANIFEST + 1)
        require(len(data) <= MAX_MANIFEST, "El manifiesto PostgreSQL excede su límite.")
        manifest = read_json(data)
        require(manifest.get("format_version") == 1 and manifest.get("engine") == "postgresql" and
                isinstance(manifest.get("server_version"), str) and
                re.fullmatch(r"19\.[0-9]+", manifest["server_version"]) and manifest.get("global_coherent") is True and
                manifest.get("consistency") == "quiesced",
                "El respaldo externo requiere un ZIP de PostgreSQL generado con --quiesced.")
        databases = manifest.get("databases")
        files = manifest.get("files")
        tenants = manifest.get("accounting_tenant_storage")
        names = archive.namelist()
        require(isinstance(databases, list) and len(databases) >= 2 and
                all(isinstance(name, str) and re.fullmatch(r"[A-Za-z_][A-Za-z0-9_-]{0,62}", name) for name in databases) and
                len(set(databases)) == len(databases) and isinstance(files, dict) and
                isinstance(tenants, list) and all(isinstance(name, str) for name in tenants) and
                set(databases[1:]) == set(tenants) and
                all(f"databases/{name}.dump" in files for name in databases) and
                len(names) == len(files) + 1 and set(names) == {*files, "manifest.json"},
                "El ZIP debe cubrir la central, las empresas y su almacenamiento declarado.")


def write_tar(destination, source, installation, byte_limit, *, postgres=False):
    required = POSTGRES_REQUIRED if postgres else REQUIRED
    names = inventory(source, required)
    if postgres:
        validate_postgres_package(source / "database/sab.zip")
    validate_recovery_material(source / "configuration/sab.env", source / "recovery/workspace-ed25519.seed")
    entries = {}
    total = 0
    metadata = None
    with tarfile.open(fileobj=destination, mode="w|", format=tarfile.PAX_FORMAT) as bundle:
        for name, original in names.items():
            entry = tarfile.TarInfo(name)
            entry.mode = 0o700 if stat.S_ISDIR(original[2]) else 0o600
            if stat.S_ISDIR(original[2]):
                entry.type = tarfile.DIRTYPE
                bundle.addfile(entry)
                entries[name] = {"kind": "directory"}
                continue
            with open_source(source / name) as (stream, current):
                require(identity(current) == original, "La captura cambió antes de conservarse.")
                total += current.st_size
                require(total <= byte_limit, "El respaldo supera el límite de datos configurado.")
                if name == "capture.json":
                    require(current.st_size <= 64 * 1024, "Los metadatos de captura exceden su límite.")
                    metadata = snapshot(stream.read(), installation, postgres=postgres)
                    stream.seek(0)
                entry.size = current.st_size
                hashed = HashingReader(stream)
                bundle.addfile(entry, hashed)
                entries[name] = {"kind": "file", "bytes": current.st_size, "sha256": hashed.digest.hexdigest()}
        require(inventory(source, required) == names, "La captura cambió mientras se preparaba el paquete.")
        manifest = {"format": FORMAT, "backup_id": str(uuid.uuid4()), "snapshot": metadata, "entries": entries}
        data = (json.dumps(manifest, ensure_ascii=False, sort_keys=True) + "\n").encode()
        require(len(data) <= MAX_MANIFEST, "El manifiesto excede su límite.")
        entry = tarfile.TarInfo("manifest.json")
        entry.mode = 0o600
        entry.size = len(data)
        bundle.addfile(entry, io.BytesIO(data))
    return manifest


def require_destination_parent(path):
    require(not path.parent.is_symlink() and path.parent.is_dir(), "Prepara un destino de respaldo fuera de la captura.")
    return path.parent.resolve()


def sync_directory(folder):
    fd = os.open(folder, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def encryption_command(args):
    return private_keyring(args.keyring) + [
        "--trust-model", "always", "--compress-algo", "none", "--output", "-",
        "--sign", "--encrypt", "--local-user", fingerprint(args.signer), "--recipient", fingerprint(args.recipient),
    ]


def file_digest(path):
    digest = hashlib.sha256()
    with open_source(path) as (stream, _):
        for data in iter(lambda: stream.read(BLOCK), b""):
            digest.update(data)
    return digest.hexdigest()


def canonical_json(payload):
    return json.dumps(payload, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode()


def receipt_bytes(args, payload):
    data = canonical_json(payload)
    command = private_keyring(args.keyring) + ["--local-user", fingerprint(args.signer), "--output", "-", "--detach-sign"]
    result = subprocess.run(command, input=data, capture_output=True, check=False)
    require(result.returncode == 0 and result.stdout, "GnuPG no confirmó la firma del recibo.")
    return (json.dumps({"data": base64.b64encode(data).decode(), "signature": base64.b64encode(result.stdout).decode()}) + "\n").encode()


def status_records(content):
    require(len(content) <= BLOCK, "El estado criptográfico del respaldo excede su límite.")
    return [line.split()[1:] for line in content.decode(errors="replace").splitlines()
            if line.startswith("[GNUPG:] ") and len(line.split()) >= 2]


def good_signature(records, signer):
    invalid = {"BADMDC", "BADSIG", "ERRSIG", "EXPKEYSIG", "EXPSIG", "REVKEYSIG", "KEYEXPIRED", "SIGEXPIRED"}
    signatures = [record for record in records if record[0] == "VALIDSIG"]
    if len(signatures) != 1 or any(record[0] in invalid for record in records):
        return False
    valid = signatures[0]
    # VALIDSIG reports both the signing key and, when present, its primary key.
    return len(valid) >= 10 and fingerprint(signer) in (valid[1], valid[10] if len(valid) > 10 else None)


def read_receipt(args, path):
    with open_source(path) as (stream, _):
        data = stream.read(BLOCK + 1)
    require(len(data) <= BLOCK, "El recibo excede su límite.")
    wrapper = read_json(data)
    require(set(wrapper) == {"data", "signature"} and all(isinstance(value, str) for value in wrapper.values()), "El recibo es inválido.")
    payload = base64.b64decode(wrapper["data"], validate=True)
    with tempfile.TemporaryDirectory(prefix="sab-proof-") as folder:
        signature = Path(folder) / "proof.sig"
        signature.write_bytes(base64.b64decode(wrapper["signature"], validate=True))
        command = private_keyring(args.keyring) + ["--status-fd", "1", "--verify", str(signature), "-"]
        result = subprocess.run(command, input=payload, capture_output=True, check=False)
    require(result.returncode == 0 and good_signature(status_records(result.stdout), args.signer), "La huella de la autoridad del recibo no coincide.")
    return read_json(payload), hashlib.sha256(data).hexdigest()


def anchor_payload(summary_, coordinate, manifest, encrypted_sha256):
    require(isinstance(coordinate, dict) and "server_uuid" in coordinate, "La base necesita una coordenada y huella de origen para iniciar los binlogs.")
    return {"format": ANCHOR_FORMAT, "backup_id": summary_["backup_id"], "installation_id": summary_["installation_id"],
            "binlog": coordinate, "manifest_sha256": hashlib.sha256(canonical_json(manifest)).hexdigest(),
            "encrypted_sha256": encrypted_sha256}


def write_anchor(anchor, signed):
    anchor = anchor.absolute()
    parent = require_destination_parent(anchor)
    work, name = tempfile.mkstemp(prefix=".sab-anchor-", dir=parent)
    try:
        with os.fdopen(work, "wb") as output:
            output.write(signed)
            output.flush()
            os.fsync(output.fileno())
        os.link(name, anchor)
        sync_directory(parent)
    finally:
        os.unlink(name)


def create(args):
    source = args.source.absolute()
    destination = args.output.absolute()
    parent = require_destination_parent(destination)
    require(not parent.is_relative_to(source.resolve()), "El destino de respaldo debe estar fuera de la captura.")
    require(not destination.exists() and not destination.is_symlink(), "Ya existe un respaldo con ese nombre.")
    anchor = getattr(args, "anchor", None)
    manifest_copy = getattr(args, "manifest_copy", None)
    postgres = getattr(args, "postgres", False)
    require(not postgres or anchor is None, "El corte PostgreSQL no admite anclas MySQL.")
    if anchor is not None:
        require(anchor.absolute() != destination and not anchor.exists() and not anchor.is_symlink() and
                not require_destination_parent(anchor.absolute()).is_relative_to(source.resolve()),
                "Selecciona una ruta nueva de ancla fuera de la captura.")
    if manifest_copy is not None:
        require(anchor is not None and manifest_copy.resolve() not in {anchor.resolve(), destination.resolve()} and
                not manifest_copy.exists() and not manifest_copy.is_symlink() and
                not require_destination_parent(manifest_copy.absolute()).is_relative_to(source.resolve()),
                "La copia privada del manifiesto requiere un ancla y una ruta nueva fuera de la captura.")
    command = encryption_command(args)
    fd, temporary = tempfile.mkstemp(prefix=".sab-backup-", dir=parent)
    try:
        with os.fdopen(fd, "wb") as output:
            process = subprocess.Popen(command, stdin=subprocess.PIPE, stdout=output, stderr=subprocess.DEVNULL)
            try:
                with process.stdin:
                    manifest = write_tar(process.stdin, source, args.installation, args.max_mib * BLOCK, postgres=postgres)
                require(process.wait() == 0, "No se confirmó la firma y el cifrado del respaldo.")
            finally:
                if process.poll() is None:
                    process.kill()
                    process.wait()
            output.flush()
            os.fsync(output.fileno())
        result = summary(manifest)
        if anchor is not None:
            signed = receipt_bytes(args, anchor_payload(result, manifest["snapshot"].get("binlog"), manifest, file_digest(Path(temporary))))
        os.link(temporary, destination)
        sync_directory(parent)
        if anchor is not None:
            write_anchor(anchor, signed)
        if manifest_copy is not None:
            write_anchor(manifest_copy, canonical_json(manifest) + b"\n")
        return result
    finally:
        os.unlink(temporary)


def docker(arguments):
    result = subprocess.run(["docker", *arguments], capture_output=True, check=False)
    require(result.returncode == 0, "Docker no pudo verificar el entorno de captura.")
    return result.stdout


def writer_states(names, database):
    require(database not in names and len(set(names)) == len(names), "Identifica los contenedores de aplicación y workers por separado.")
    statuses = json.loads(docker(["inspect", "--type=container", "--", *names]))
    checkpoints = []
    for entry in statuses:
        state = entry["State"]
        require(state["Status"] in {"created", "exited"} and not state["Restarting"], "Detén todos los procesos de escritura antes de respaldar.")
        checkpoints.append((entry["Id"], state["StartedAt"], state["FinishedAt"]))
    require(len(checkpoints) == len(names), "Falta comprobar un proceso de escritura.")
    return checkpoints


def copy_plaintext(source, target, capacity):
    with open_source(source) as (stream, info), target.open("xb") as output:
        require(info.st_size <= capacity, "La captura supera el límite de datos configurado.")
        shutil.copyfileobj(stream, output, BLOCK)
        require(output.tell() == info.st_size, "La captura cambió mientras se copiaba un componente.")
        return capacity - output.tell()


def copy_tree(source, target, capacity):
    require(source.is_dir() and not source.is_symlink(), "Falta un directorio original de almacenamiento privado.")
    target.mkdir(mode=0o700, parents=True)
    before = identity(source.lstat())
    for path in sorted(source.iterdir()):
        output = target / path.name
        info = path.lstat()
        if stat.S_ISDIR(info.st_mode):
            capacity = copy_tree(path, output, capacity)
        else:
            capacity = copy_plaintext(path, output, capacity)
    require(identity(source.lstat()) == before, "El almacenamiento cambió mientras se realizaba la captura.")
    return capacity


def mysql_dump(args, path):
    command = ["docker", "exec", args.mysql, "mysqldump", "--defaults-extra-file=" + args.mysql_options,
               "--protocol=socket", "--single-transaction", "--skip-lock-tables", "--no-tablespaces", "--routines",
               "--events", "--triggers", "--hex-blob", "--set-gtid-purged=OFF"]
    command += ["--databases", *args.schema]
    with path.open("xb") as output:
        process = subprocess.Popen(command, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)
        try:
            with process.stdout:
                for data in iter(lambda: process.stdout.read(BLOCK), b""):
                    require(output.tell() + len(data) <= args.max_mib * BLOCK, "La base supera el límite del respaldo.")
                    output.write(data)
            require(process.wait() == 0 and output.tell() > 0, "MySQL no confirmó una copia completa.")
            return output.tell()
        finally:
            if process.poll() is None:
                process.kill()
                process.wait()


def mysql_exchange(process, statement, marker):
    process.stdin.write((statement + "\nSELECT '" + marker + "', @@server_uuid;\n").encode())
    process.stdin.flush()
    lines = []
    with selectors.DefaultSelector() as ready:
        ready.register(process.stdout, selectors.EVENT_READ)
        while ready.select(timeout=60):
            line = process.stdout.readline().decode().rstrip("\r\n")
            if line.startswith(marker + "\t"):
                return line.split("\t")[1], lines
            if not line:
                break
            lines.append(line)
            require(len(lines) <= MAX_ENTRIES, "El registro de tenants excede su límite de captura.")
    raise BackupError("MySQL no confirmó el bloqueo y el inventario del respaldo.")


def log_name(name):
    require(isinstance(name, str) and re.fullmatch(r"[A-Za-z0-9_-][A-Za-z0-9_.-]*\.[0-9]{6,10}", name), "Nombre de binlog inválido.")
    return name


def log_path(base, name):
    name = log_name(name)
    require(isinstance(base, str) and re.fullmatch(r"/[A-Za-z0-9_./-]+", base) and
            not any(p in {"", ".", ".."} for p in base[1:].split("/")) and name.rsplit(".", 1)[0] == base.rsplit("/", 1)[-1],
            "La ruta de binlogs no coincide con el servidor.")
    return base.rsplit("/", 1)[0] + "/" + name


def digest_log_prefix(stream, length):
    digest = hashlib.sha256()
    read = 0
    while read < length:
        block = stream.read(min(BLOCK, length - read))
        require(block, "El binlog no conserva la coordenada indicada.")
        if read <= 21 < read + len(block):
            # MySQL clears BINLOG_IN_USE_F in the first FDE when rotating.
            index = 21 - read
            block = block[:index] + bytes([block[index] & ~1]) + block[index + 1:]
        digest.update(block)
        read += len(block)
    return digest.hexdigest()


def mysql_log_prefix(container, path, length):
    command = ["docker", "exec", container, "head", "-c", str(length), path]
    with subprocess.Popen(command, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL) as process:
        try:
            digest = digest_log_prefix(process.stdout, length)
            require(process.wait() == 0, "MySQL no entregó la huella de la coordenada.")
            return digest
        finally:
            if process.poll() is None:
                process.kill()


def fde_end(header):
    require(len(header) == 23 and header[:4] == b"\xfe\x62\x69\x6e" and header[8] == 15,
            "El binlog carece del encabezado de formato MySQL.")
    length = struct.unpack_from("<I", header, 13)[0]
    require(19 <= length <= 65536, "El encabezado de formato del binlog excede su límite.")
    return 4 + length


@contextlib.contextmanager
def locked_mysql(args):
    command = ["docker", "exec", "-i", args.mysql, "mysql", "--defaults-extra-file=" + args.mysql_options,
               "--protocol=socket", "--batch", "--skip-column-names", "--unbuffered", "--skip-reconnect"]
    with subprocess.Popen(command, stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, bufsize=0) as process:
        try:
            registry = args.schema[0]
            statement = "FLUSH TABLES WITH READ LOCK; SELECT CONCAT('tenant=', uuid) FROM `" + registry + "`.websites ORDER BY uuid;"
            if args.with_binlog:
                statement += " SELECT CONCAT('binlog=', @@log_bin_basename); SHOW MASTER STATUS;"
            identity_, output = mysql_exchange(process, statement, "RF25_LOCKED")
            registered = [line.removeprefix("tenant=") for line in output if line.startswith("tenant=")]
            require(sorted(registered) == sorted(args.schema[1:]), "Los esquemas solicitados no coinciden con el registro completo de tenants.")
            position = None
            if args.with_binlog:
                paths = [line.removeprefix("binlog=") for line in output if line.startswith("binlog=")]
                rows = [line.split("\t") for line in output if not line.startswith(("tenant=", "binlog="))]
                require(len(paths) == 1 and len(rows) == 1 and len(rows[0]) >= 2, "MySQL no entregó la coordenada del binlog.")
                file, offset = rows[0][0], int(rows[0][1])
                require(offset >= 4, "MySQL entregó una coordenada de base inválida.")
                position = {"file": file, "position": offset, "server_uuid": canonical_uuid(identity_),
                            "prefix_sha256": mysql_log_prefix(args.mysql, log_path(paths[0], file), offset)}
            yield position
            if position is not None:
                server, rows = mysql_exchange(process, "SHOW MASTER STATUS;", "RF25_RECHECK")
                require(server == identity_ and len(rows) == 1 and rows[0].split("\t")[:2] ==
                        [position["file"], str(position["position"])] and
                        mysql_log_prefix(args.mysql, log_path(paths[0], position["file"]), position["position"]) == position["prefix_sha256"],
                        "La posición de MySQL cambió durante la captura.")
            final, _ = mysql_exchange(process, "UNLOCK TABLES;", "RF25_UNLOCKED")
            require(final == identity_, "El servidor MySQL cambió durante la captura.")
        finally:
            process.stdin.close()
            if process.poll() is None:
                try:
                    process.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    process.kill()


def validate_recovery_material(environment, seed):
    with open_source(seed) as (_, detail):
        require(detail.st_size == 32, "La semilla de firma local debe conservar sus 32 bytes.")
    with open_source(environment) as (stream, detail):
        require(detail.st_size <= BLOCK, "La configuración del respaldo supera su límite.")
        values = re.findall(rb"^APP_KEY[ \t]*=[ \t]*([^\r\n]+)", stream.read(BLOCK + 1), re.M)
    require(len(values) == 1, "La configuración del respaldo debe conservar APP_KEY.")
    value = values[0].strip().strip(b"\"'")
    if value.startswith(b"base64:"):
        value = base64.b64decode(value[7:], validate=True)
    require(len(value) in {16, 32}, "La configuración del respaldo conserva una APP_KEY inválida.")


def capture_writers(args):
    name = re.compile(r"[A-Za-z0-9_][A-Za-z0-9_.-]*")
    require(name.fullmatch(args.mysql) and all(name.fullmatch(item) for item in args.writer), "Indica nombres de contenedor válidos.")
    require(args.mysql_options.startswith("/") and "\n" not in args.mysql_options, "Indica un archivo privado de opciones dentro de MySQL.")
    require(len(args.schema) >= 2 and len(set(args.schema)) == len(args.schema) and
            all(re.fullmatch(r"[A-Za-z0-9_]{1,64}", schema) for schema in args.schema), "Indica el registro central seguido de sus esquemas de tenant.")
    writers = writer_states(args.writer, args.mysql)
    require(args.staging.is_dir() and not args.staging.is_symlink() and args.staging.stat().st_uid == os.getuid() and
            not args.staging.stat().st_mode & 0o077, "Prepara un directorio local privado para la captura temporal.")
    return writers


def capture(args):
    # Application writers stay offline while the SQL and files are copied.
    require(args.anchor is None or args.with_binlog, "La captura con ancla requiere la coordenada del binlog.")
    writers = capture_writers(args)
    source_trees = [args.tenant_files, args.private_files, args.public_uploads, args.staging]
    destination = args.output.absolute().parent.resolve()
    require(not any(destination.is_relative_to(tree.resolve()) for tree in source_trees), "El destino debe estar fuera del almacenamiento original y temporal.")
    require(not any(args.staging.resolve().is_relative_to(tree.resolve()) for tree in source_trees[:-1]), "Separa la captura temporal del almacenamiento que vas a copiar.")
    with tempfile.TemporaryDirectory(prefix="sab-capture-", dir=args.staging) as temporary:
        stage = Path(temporary)
        for part in ("database", "configuration", "recovery"):
            (stage / part).mkdir(mode=0o700)
        with locked_mysql(args) as position:
            time_start = dt.datetime.now(dt.timezone.utc).isoformat(timespec="seconds").replace("+00:00", "Z")
            remaining = args.max_mib * BLOCK - mysql_dump(args, stage / "database/sab.sql")
            remaining = copy_plaintext(args.configuration, stage / "configuration/sab.env", remaining)
            remaining = copy_plaintext(args.workspace_seed, stage / "recovery/workspace-ed25519.seed", remaining)
            remaining = copy_tree(args.tenant_files, stage / "storage/tenants", remaining)
            remaining = copy_tree(args.private_files, stage / "storage/accounting/private", remaining)
            copy_tree(args.public_uploads, stage / "storage/uploads", remaining)
            require(writers == writer_states(args.writer, args.mysql), "Un proceso de escritura cambió durante la captura.")
        metadata = {"format": SNAPSHOT_FORMAT, "installation_id": args.installation, "captured_at": time_start, "schemas": args.schema,
                    "coordination": {"sql_global_read_lock": True, "declared_writers_stopped": len(writers)}}
        if position is not None:
            metadata["binlog"] = position
        (stage / "capture.json").write_text(json.dumps(metadata, ensure_ascii=False) + "\n")
        return create(argparse.Namespace(**{**vars(args), "source": stage}))


def verify_members(bundle, installation, byte_limit):
    members = {}
    manifest_member = None
    total = 0
    for member in bundle:
        name = member.name
        require(not set(member.pax_headers) - {"path"}, "El paquete contiene atributos de archivo no admitidos.")
        if name == "manifest.json":
            require(manifest_member is None and member.type == tarfile.REGTYPE and 0 < member.size <= MAX_MANIFEST, "El manifiesto del respaldo es inválido.")
            manifest_member = member
            continue
        logical_name(name)
        require(manifest_member is None and name not in members and len(members) < MAX_ENTRIES, "El paquete contiene entradas adicionales, repetidas o mal ordenadas.")
        require(member.type in {tarfile.REGTYPE, tarfile.DIRTYPE} and member.size >= 0, "El paquete contiene enlaces o archivos especiales.")
        total += member.size
        require(total <= byte_limit, "El respaldo supera el límite de datos configurado.")
        members[name] = member
    require(manifest_member is not None, "Falta el manifiesto firmado.")
    end = manifest_member.offset_data + (manifest_member.size + 511) // 512 * 512
    bundle.fileobj.seek(end)
    padding = bundle.fileobj.read(tarfile.RECORDSIZE + 1)
    require(1024 <= len(padding) <= tarfile.RECORDSIZE and not any(padding), "El paquete contiene datos fuera de su estructura TAR.")
    with bundle.extractfile(manifest_member) as data:
        manifest = read_json(data.read())
    require(manifest.get("format") == FORMAT, "Versión de respaldo no admitida.")
    canonical_uuid(manifest.get("backup_id"))
    inventory_ = manifest.get("entries")
    require(isinstance(inventory_, dict) and set(inventory_) == set(members), "Los componentes del respaldo no coinciden con el manifiesto.")
    metadata = manifest.get("snapshot")
    postgres = isinstance(metadata, dict) and metadata.get("format") == POSTGRES_SNAPSHOT_FORMAT
    required = POSTGRES_REQUIRED if postgres else REQUIRED
    for name, kind in required.items():
        require(isinstance(inventory_.get(name), dict) and inventory_[name].get("kind") == kind,
                "El respaldo no incluye todos los componentes exigidos.")
    for name, member in members.items():
        declared = inventory_[name]
        require(isinstance(declared, dict), "El manifiesto contiene un componente inválido.")
        kind = declared.get("kind")
        if member.type == tarfile.DIRTYPE:
            require(declared == {"kind": "directory"} and member.size == 0, "Un directorio discrepa del manifiesto.")
        else:
            require(kind == "file" and type(declared.get("bytes")) is int and declared["bytes"] == member.size and
                    isinstance(declared.get("sha256"), str) and re.fullmatch(r"[0-9a-f]{64}", declared["sha256"]), "Un archivo discrepa del manifiesto.")
        for parent in PurePosixPath(name).parents:
            if parent != PurePosixPath("."):
                require(parent.as_posix() in members and members[parent.as_posix()].type == tarfile.DIRTYPE,
                        "El paquete no contiene la estructura de directorios declarada.")
    with bundle.extractfile(members["capture.json"]) as data:
        require(members["capture.json"].size <= 64 * 1024, "Los metadatos de captura exceden su límite.")
        original = snapshot(data.read(), installation, postgres=postgres)
    require(original == manifest.get("snapshot"), "La captura y el manifiesto corresponden a ubicaciones distintas.")
    return manifest, members


def unpack(archive, folder, installation, byte_limit):
    with tarfile.open(archive, "r:") as bundle:
        manifest, members = verify_members(bundle, installation, byte_limit)
        require(shutil.disk_usage(folder).free >= sum(member.size for member in members.values()),
                "Hace falta espacio para los archivos recuperados además del TAR temporal.")
        for name, member in sorted(members.items()):
            target = folder / name
            if member.type == tarfile.DIRTYPE:
                target.mkdir(mode=0o700)
                continue
            with bundle.extractfile(member) as source, target.open("xb") as output:
                hashed = HashingReader(source)
                shutil.copyfileobj(hashed, output, BLOCK)
                require(output.tell() == member.size and hashed.digest.hexdigest() == manifest["entries"][name]["sha256"],
                        "Los bytes recuperados no coinciden con el manifiesto.")
                output.flush()
                os.fsync(output.fileno())
            target.chmod(0o600)
        with (folder / "manifest.json").open("xb") as output:
            output.write((json.dumps(manifest, ensure_ascii=False, sort_keys=True, indent=2) + "\n").encode())
            output.flush()
            os.fsync(output.fileno())
        for name, member in reversed(sorted(members.items())):
            if member.type == tarfile.DIRTYPE:
                sync_directory(folder / name)
        sync_directory(folder)
        validate_recovery_material(folder / "configuration/sab.env", folder / "recovery/workspace-ed25519.seed")
        if manifest["snapshot"]["format"] == POSTGRES_SNAPSHOT_FORMAT:
            validate_postgres_package(folder / "database/sab.zip")
    return manifest


def publish_directory(source, destination):
    # Linux renameat2 makes the prepared tree visible in one operation and
    # rejects a destination claimed by another recovery process.
    os_call = getattr(ctypes.CDLL(None, use_errno=True), "renameat2", None)
    require(os_call is not None, "La publicación de recuperación requiere renameat2 de Linux.")
    os_call.argtypes = [ctypes.c_int, ctypes.c_char_p, ctypes.c_int, ctypes.c_char_p, ctypes.c_uint]
    os_call.restype = ctypes.c_int
    require(os_call(-100, os.fsencode(source), -100, os.fsencode(destination), 1) == 0,
            "No se pudo publicar el directorio recuperado sin reemplazar datos.")


def decrypt_file(args, encrypted, output_path, limit):
    with tempfile.TemporaryFile() as status, output_path.open("xb") as output:
        command = private_keyring(args.keyring) + [
            "--status-fd", str(status.fileno()), "--max-output", str(limit),
            "--output", "-", "--decrypt", str(encrypted.absolute()),
        ]
        result = subprocess.run(command, pass_fds=[status.fileno()], stdout=output, stderr=subprocess.DEVNULL, check=False)
        status.seek(0)
        reports = status_records(status.read(BLOCK + 1))
    require(result.returncode == 0 and ["DECRYPTION_OKAY"] in reports and good_signature(reports, args.signer),
            "El respaldo no se pudo autenticar con la huella de origen indicada.")


def restore(args):
    destination = args.output.absolute()
    parent = require_destination_parent(destination)
    require(not destination.exists() and not destination.is_symlink(), "Elige un directorio nuevo para el ensayo de recuperación.")
    byte_limit = args.max_mib * BLOCK
    free = shutil.disk_usage(parent).free
    require(free > 0, "Hace falta espacio libre para la copia verificada.")
    with tempfile.TemporaryDirectory(prefix=".sab-restore-", dir=parent) as temporary:
        staging = Path(temporary)
        archive = staging / "verified.tar"
        decrypt_file(args, args.input, archive, min(free, byte_limit + MAX_MANIFEST + MAX_ENTRIES * 2048))
        output_root = staging / "ready"
        recovered = output_root / "snapshot"
        output_root.mkdir(mode=0o700)
        recovered.mkdir(mode=0o700)
        manifest = unpack(archive, recovered, args.installation, byte_limit)
        sync_directory(output_root)
        sync_directory(parent)
        publish_directory(output_root, destination)
        sync_directory(parent)
    return summary(manifest)


def summary(manifest):
    return {
        "format": manifest["format"], "backup_id": manifest["backup_id"],
        "installation_id": manifest["snapshot"]["installation_id"],
        "captured_at": manifest["snapshot"]["captured_at"],
        "entries": len(manifest["entries"]),
    }


def main():
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    actions = parser.add_subparsers(dest="action", required=True)
    create_parser = actions.add_parser("create")
    create_parser.add_argument("--source", type=Path, required=True)
    create_parser.add_argument("--postgres", action="store_true")
    create_parser.add_argument("--recipient", required=True)
    restore_parser = actions.add_parser("restore")
    restore_parser.add_argument("--input", type=Path, required=True)
    capture_parser = actions.add_parser("capture")
    capture_parser.add_argument("--recipient", required=True)
    capture_parser.add_argument("--mysql", required=True)
    capture_parser.add_argument("--mysql-options", required=True)
    capture_parser.add_argument("--schema", action="append", required=True)
    capture_parser.add_argument("--writer", action="append", required=True)
    capture_parser.add_argument("--with-binlog", action="store_true")
    for flag in ("staging", "configuration", "workspace-seed", "tenant-files", "private-files", "public-uploads"):
        capture_parser.add_argument("--" + flag, type=Path, required=True)
    for action in (create_parser, restore_parser, capture_parser):
        action.add_argument("--keyring", type=Path, required=True)
        action.add_argument("--signer", required=True)
        action.add_argument("--installation", required=True)
        action.add_argument("--output", type=Path, required=True)
        action.add_argument("--max-mib", type=int, default=102400)
    for action in (create_parser, capture_parser):
        action.add_argument("--anchor", type=Path)
        action.add_argument("--manifest-copy", type=Path)
    args = parser.parse_args()
    try:
        canonical_uuid(args.installation)
        require(args.max_mib > 0, "Indica un límite de respaldo positivo.")
        result = {"create": create, "capture": capture, "restore": restore}[args.action](args)
        print(json.dumps(result, ensure_ascii=False))
        return 0
    except BackupError as error:
        print(str(error), file=sys.stderr)
    except (OSError, ValueError, KeyError, tarfile.TarError, zipfile.BadZipFile):
        print("El respaldo no se confirmó. Revisa el acceso, los metadatos y las herramientas del operador.", file=sys.stderr)
    return 1


if __name__ == "__main__":
    sys.exit(main())
