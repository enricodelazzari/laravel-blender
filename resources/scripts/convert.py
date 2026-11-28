# SPDX-FileCopyrightText: 2026 MAIZE SRL <info@maize.io>
# SPDX-License-Identifier: GPL-3.0-or-later
#
# These scripts run inside Blender and use its Python API (bpy), so they are
# licensed under the GNU GPL like Blender itself. See resources/scripts/LICENSE.

"""
laravel-blender: convert a 3D file into another format.

Arguments (after `--`):
    --output PATH            destination file, the format is guessed from the extension
    --input PATH             source file (omit it to use the file opened by Blender)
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
parser.add_argument("--output", required=True)
parser.add_argument("--import-options", default="{}")
parser.add_argument("--export-options", default="{}")
args = parser.parse_args(laravel_blender.arguments())

if args.input:
    laravel_blender.load(args.input, json.loads(args.import_options))

laravel_blender.save(args.output, json.loads(args.export_options))

laravel_blender.output({
    "input": os.path.abspath(args.input) if args.input else (bpy.data.filepath or None),
    "output": os.path.abspath(args.output),
    "objects": len(bpy.data.objects),
    "meshes": len(bpy.data.meshes),
    "materials": len(bpy.data.materials),
})
