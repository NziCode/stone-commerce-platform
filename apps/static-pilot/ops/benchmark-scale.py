import argparse
import json
import os
from pathlib import Path
import shutil
import stat
import tempfile
import time

parser = argparse.ArgumentParser()
parser.add_argument("release", type=Path)
parser.add_argument("scratch", type=Path)
parser.add_argument("--max-bytes", type=int, default=536870912)
parser.add_argument("--max-entries", type=int, default=100000)
args = parser.parse_args()
source = args.release.resolve(strict=True)
scratch = args.scratch.resolve(strict=True)
if source == scratch or source in scratch.parents:
    parser.error("Scratch must be outside the source release.")

def inventory(*roots):
    entries = {}
    unique_blocks_4k = {}
    files = dirs = logical = 0
    for root in roots:
        for directory, children, names in os.walk(root):
            for path in [Path(directory), *(Path(directory) / name for name in names)]:
                info = path.lstat()
                if stat.S_ISLNK(info.st_mode):
                    raise RuntimeError(f"Unexpected symlink: {path}")
                if stat.S_ISDIR(info.st_mode):
                    dirs += 1
                else:
                    files += 1
                    logical += info.st_size
                unique_blocks_4k[(info.st_dev, info.st_ino)] = 0 if stat.S_ISDIR(info.st_mode) else ((info.st_size + 4095) // 4096) * 4096
                allocated = getattr(info, "st_blocks", None)
                entries[(info.st_dev, info.st_ino)] = None if allocated is None else allocated * 512
            if any((Path(directory) / name).is_symlink() for name in children):
                raise RuntimeError("Unexpected directory symlink")
    return dict(files=files, directories=dirs, unique_file_and_directory_ids=len(entries),
                logical_bytes=logical, estimated_file_bytes_4k=sum(unique_blocks_4k.values()),
                allocated_bytes=sum(entries.values()) if None not in entries.values() else None)

def print_row(label, **fields):
    print(json.dumps(dict(stage=label, **fields)), flush=True)

initial = inventory(source)
if initial["logical_bytes"] > args.max_bytes or initial["files"] + initial["directories"] > args.max_entries:
    raise RuntimeError("Fixture exceeds benchmark limit")
print_row("source", **initial)
with tempfile.TemporaryDirectory(prefix="b04d-bench-", dir=scratch) as temporary:
    work = Path(temporary).resolve()
    if work.parent != scratch or not work.name.startswith("b04d-bench-"):
        raise RuntimeError("Unexpected scratch path")
    for mode, copier in (("copy", shutil.copy2), ("hardlink", os.link)):
        target = work / mode
        started = time.perf_counter()
        try:
            shutil.copytree(source, target, copy_function=copier)
        except shutil.Error as error:
            print_row(mode, error_count=len(error.args[0]), first_error=str(error.args[0][0]))
            shutil.rmtree(target)
            continue
        elapsed = time.perf_counter() - started
        changed = []
        started = time.perf_counter()
        for locale in ("fa", "en"):
            for relative in (f"{locale}/stones", f"{locale}/stones/p-0001"):
                directory = target / relative
                segments = [file for segment in directory.glob("__next.*") if segment.is_dir()
                            for file in segment.rglob("*.txt")]
                for file in [*directory.glob("*"), *segments]:
                    if not file.is_file() or file.suffix not in {".html", ".txt"}:
                        continue
                    old = file.read_bytes()
                    new = old.replace(b"B04C-000000", b"B04C-000001")
                    if old == new:
                        continue
                    candidate = file.with_suffix(file.suffix + ".tmp")
                    candidate.write_bytes(new)
                    os.replace(candidate, file)
                    assert (source / file.relative_to(target)).read_bytes() == old
                    changed.append(file.relative_to(target).as_posix())
        refresh = time.perf_counter() - started
        if not changed:
            raise RuntimeError("Expected fixture did not contain the revision marker")
        print_row(mode, clone_seconds=elapsed, refresh_seconds=refresh,
                  changed_files=len(changed), **inventory(source, target))
        shutil.rmtree(target)
