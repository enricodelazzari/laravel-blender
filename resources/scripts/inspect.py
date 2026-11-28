# SPDX-FileCopyrightText: 2026 MAIZE SRL <info@maize.io>
# SPDX-License-Identifier: GPL-3.0-or-later
#
# These scripts run inside Blender and use its Python API (bpy), so they are
# licensed under the GNU GPL like Blender itself. See resources/scripts/LICENSE.

"""
laravel-blender: print a JSON description of the opened file.

Usage (arguments after `--`):
    --input PATH   file to import before inspecting (omit it for the .blend opened by Blender)
"""

import argparse
import json
import os
import sys

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import bpy  # noqa: E402
import laravel_blender  # noqa: E402


def vector(value):
    return [round(component, 6) for component in value]


def mesh_stats(obj):
    mesh = obj.data
    return {
        "vertices": len(mesh.vertices),
        "edges": len(mesh.edges),
        "faces": len(mesh.polygons),
        "triangles": sum(len(polygon.vertices) - 2 for polygon in mesh.polygons),
    }


def describe_object(obj):
    data = {
        "name": obj.name,
        "type": obj.type,
        "parent": obj.parent.name if obj.parent else None,
        "location": vector(obj.location),
        "rotation": vector(obj.rotation_euler),
        "scale": vector(obj.scale),
        "dimensions": vector(obj.dimensions),
        "visible": not obj.hide_render,
        "collections": [collection.name for collection in obj.users_collection],
        "materials": [slot.material.name for slot in obj.material_slots if slot.material],
    }
    if obj.type == "MESH":
        data["mesh"] = mesh_stats(obj)
    if obj.type == "CAMERA":
        data["camera"] = {"type": obj.data.type, "lens": obj.data.lens}
    if obj.type == "LIGHT":
        data["light"] = {"type": obj.data.type, "energy": obj.data.energy}
    return data


def describe_scene(scene):
    render = scene.render
    return {
        "name": scene.name,
        "engine": render.engine,
        "camera": scene.camera.name if scene.camera else None,
        "frame_start": scene.frame_start,
        "frame_end": scene.frame_end,
        "frame_step": scene.frame_step,
        "fps": render.fps / render.fps_base,
        "resolution": {
            "x": render.resolution_x,
            "y": render.resolution_y,
            "percentage": render.resolution_percentage,
        },
        "output": {
            "path": render.filepath,
            "format": render.image_settings.file_format,
        },
        "objects": [obj.name for obj in scene.objects],
    }


parser = argparse.ArgumentParser(prog="laravel-blender-inspect")
parser.add_argument("--input")
parser.add_argument("--import-options", default="{}")
args = parser.parse_args(laravel_blender.arguments())

if args.input:
    laravel_blender.load(args.input, json.loads(args.import_options))

laravel_blender.output({
    "blender": bpy.app.version_string,
    "file": os.path.abspath(args.input) if args.input else (bpy.data.filepath or None),
    "scenes": [describe_scene(scene) for scene in bpy.data.scenes],
    "objects": [describe_object(obj) for obj in bpy.data.objects],
    "materials": [material.name for material in bpy.data.materials],
    "collections": [collection.name for collection in bpy.data.collections],
    "images": [image.name for image in bpy.data.images],
    "actions": [action.name for action in bpy.data.actions],
})
