"""Account for the stored layers and expanded tar streams in a Docker save archive."""

import gzip
import json
import sys
import tarfile


def layer_bytes(file, member_size):
    header = file.peek(512)[:512]
    if header.startswith(b"\x1f\x8b"):
        with gzip.GzipFile(fileobj=file) as expanded:
            size = sum(len(chunk) for chunk in iter(lambda: expanded.read(1024 * 1024), b""))
        return member_size + size
    if header == bytes(512):
        return 2 * member_size
    try:
        tarfile.TarInfo.frombuf(header, "utf-8", "surrogateescape")
    except tarfile.HeaderError:
        return None
    return 2 * member_size


def archive_bytes(path):
    manifest = None
    sizes = {}
    with tarfile.open(path, "r|*") as archive:
        for member in archive:
            if not member.isfile():
                continue
            name = member.name.removeprefix("./")
            if name == "manifest.json":
                manifest = json.load(archive.extractfile(member))
            elif name.startswith("blobs/sha256/") or name.rsplit("/", 1)[-1] == "layer.tar":
                sizes[name] = layer_bytes(archive.extractfile(member), member.size)
    if not manifest:
        raise ValueError("falta el manifiesto de Docker")
    layers = {layer.removeprefix("./") for image in manifest for layer in image["Layers"]}
    if not layers or any(sizes.get(layer) is None for layer in layers):
        raise ValueError("el manifiesto refiere una capa ausente o un formato sin medición")
    return sum(sizes[layer] for layer in layers)


if __name__ == "__main__":
    if len(sys.argv) < 2:
        sys.exit("Se requiere al menos un archivo de imagen de Docker.")
    try:
        print(sum(archive_bytes(path) for path in sys.argv[1:]))
    except (OSError, EOFError, tarfile.TarError, KeyError, TypeError, ValueError) as error:
        sys.exit(f"No se pudo medir la imagen de QA: {error}")
