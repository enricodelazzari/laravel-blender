# SPDX-FileCopyrightText: 2026 MAIZE SRL <info@maize.io>
# SPDX-License-Identifier: GPL-3.0-or-later
#
# These scripts run inside Blender and use its Python API (bpy), so they are
# licensed under the GNU GPL like Blender itself. See resources/scripts/LICENSE.

"""
laravel-blender: convert a 3D file into another format, or several files in a single process.

Arguments (after `--`):
    --output PATH            destination file, the format is guessed from the extension
    --input PATH             source file (omit it to use the file opened by Blender)
    --batch JSON             several conversions instead of --input and --output: [{"input": ..., "output": ...}]
    --import-options JSON    keyword arguments for the import operator
    --export-options JSON    keyword arguments for the export operator
"""

import argparse
import json
import os
import sys

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import bpy  # noqa: E402
import laravel_blender  # noqa: E402

parser = argparse.ArgumentParser(prog="laravel-blender-convert")
parser.add_argument("--input")
parser.add_argument("--output")
parser.add_argument("--batch")
parser.add_argument("--import-options", default="{}")
parser.add_argument("--export-options", default="{}")
args = parser.parse_args(laravel_blender.arguments())
import_options = json.loads(args.import_options)
export_options = json.loads(args.export_options)


def describe(input_path, output_path):
    return {
        "input": os.path.abspath(input_path) if input_path else (bpy.data.filepath or None),
        "output": os.path.abspath(output_path),
        "objects": len(bpy.data.objects),
        "meshes": len(bpy.data.meshes),
        "materials": len(bpy.data.materials),
    }


if args.batch is not None:
    # Every file is loaded into a fresh scene (or opened, for .blend files): a failed
    # conversion is reported and the next ones still run, then the script fails.
    conversions = []
    for item in json.loads(args.batch):
        try:
            # Some importers (e.g. OBJ) do not fail on a missing file: they would export an empty scene.
            if not os.path.isfile(item["input"]):
                raise RuntimeError("File not found: %s" % os.path.abspath(item["input"]))
            laravel_blender.load(item["input"], import_options)
            laravel_blender.save(item["output"], export_options)
            print("Saved: '%s'" % os.path.abspath(item["output"]))
            conversions.append(describe(item["input"], item["output"]))
        except Exception as error:  # noqa: BLE001 - reported to PHP, then raised below
            print("Error: Unable to convert %s: %s" % (item["input"], error))
            conversions.append({
                "input": os.path.abspath(item["input"]),
                "output": os.path.abspath(item["output"]),
                "error": str(error),
            })
        sys.stdout.flush()

    laravel_blender.output({"conversions": conversions})
    failed = [conversion for conversion in conversions if "error" in conversion]
    if failed:
        raise RuntimeError("%d of %d conversions failed: %s" % (
            len(failed),
            len(conversions),
            "; ".join("%s (%s)" % (conversion["input"], conversion["error"]) for conversion in failed),
        ))
else:
    if not args.output:
        parser.error("the --output argument is required")

    if args.input:
        laravel_blender.load(args.input, import_options)

    laravel_blender.save(args.output, export_options)

    laravel_blender.output(describe(args.input, args.output))
