import gzip
import io
import json
from pathlib import Path
import subprocess
import sys
import tarfile
import tempfile
import unittest


SCRIPT = Path(__file__).with_name("staging-gemini-image-bytes.py")


def add_member(archive, name, data):
    member = tarfile.TarInfo(name)
    member.size = len(data)
    archive.addfile(member, io.BytesIO(data))


def save_image(path, layers):
    with tarfile.open(path, "w:gz") as archive:
        for name, data in layers.items():
            add_member(archive, name, data)
        add_member(archive, "manifest.json", json.dumps([{"Layers": list(layers)}]).encode())


class ImageBytesTest(unittest.TestCase):
    def test_sums_compressed_content_and_expanded_streams(self):
        layer = io.BytesIO()
        with tarfile.open(fileobj=layer, mode="w:") as archive:
            add_member(archive, "data.txt", b"x" * 100_000)
        raw = layer.getvalue()
        compressed = gzip.compress(raw)
        with tempfile.TemporaryDirectory() as directory:
            first = Path(directory) / "api.tar.gz"
            second = Path(directory) / "panel.tar.gz"
            save_image(first, {"blobs/sha256/" + "a" * 64: compressed})
            save_image(second, {"legacy/layer.tar": raw})
            run = subprocess.run([sys.executable, SCRIPT, first, second], capture_output=True, text=True)
        self.assertEqual(run.returncode, 0, run.stderr)
        self.assertEqual(int(run.stdout), len(compressed) + 3 * len(raw))

    def test_fails_without_a_measurable_layer(self):
        with tempfile.TemporaryDirectory() as directory:
            unknown = Path(directory) / "unknown.tar.gz"
            save_image(unknown, {"blobs/sha256/" + "b" * 64: b"unsupported"})
            run = subprocess.run([sys.executable, SCRIPT, unknown], capture_output=True, text=True)
        self.assertNotEqual(run.returncode, 0)
        self.assertEqual(run.stdout, "")
        self.assertIn("una capa ausente o un formato sin medición", run.stderr)


if __name__ == "__main__":
    unittest.main()
