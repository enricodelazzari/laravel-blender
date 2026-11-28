# SPDX-FileCopyrightText: 2026 MAIZE SRL <info@maize.io>
# SPDX-License-Identifier: GPL-3.0-or-later
#
# These scripts run inside Blender and use its Python API (bpy), so they are
# licensed under the GNU GPL like Blender itself. See resources/scripts/LICENSE.

"""
laravel-blender: prepare a scene to render a thumbnail of a 3D file.

It loads the file, adds a camera framing all the visible objects and, when
the scene has none, some lights. The render itself is done by the next steps
of the command line (render settings, then `laravel_blender.render_still`, or
`laravel_blender.render_views` for several points of view).

Arguments (after `--`):
    --input PATH             file to import (omit it to use the .blend opened by Blender)
    --size PIXELS            width and height of the thumbnail
    --options JSON           elevation, azimuth, margin, lens, engine, lights, world_color, import_options
"""

import argparse
import json
import os
import sys

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import bpy  # noqa: E402
import laravel_blender  # noqa: E402

parser = argparse.ArgumentParser(prog="laravel-blender-thumbnail")
parser.add_argument("--input")
parser.add_argument("--size", type=int, default=512)
parser.add_argument("--options", default="{}")
args = parser.parse_args(laravel_blender.arguments())
options = json.loads(args.options)

if args.input:
    laravel_blender.load(args.input, options.get("import_options") or {})

scene = bpy.context.scene
view_layer = bpy.context.view_layer
render = scene.render

# Engine: Cycles on the CPU works on servers without GPU or display.
engine = laravel_blender.engine_identifier(options.get("engine") or "CYCLES")
render.engine = engine
if engine == "CYCLES":
    scene.cycles.device = "CPU"
    laravel_blender.set_denoising(scene, laravel_blender.denoising_available())

render.resolution_x = args.size
render.resolution_y = args.size
render.resolution_percentage = 100
render.use_border = False

# Objects to frame: visible geometry of the view layer.
corners = laravel_blender.visible_corners()

# Camera looking at the center: azimuth 0 is the front view (-Y), elevation 90 the top view.
camera_data = bpy.data.cameras.new("LaravelBlenderThumbnailCamera")
camera_data.sensor_fit = "AUTO"
camera = bpy.data.objects.new("LaravelBlenderThumbnailCamera", camera_data)
scene.collection.objects.link(camera)
scene.camera = camera
laravel_blender.frame_camera(
    camera,
    corners,
    options.get("elevation", 25),
    options.get("azimuth", 35),
    options.get("margin", 0.08),
    options.get("lens", 50),
)

# Lighting, only when the scene has none (or when forced): it follows the camera azimuth.
lights = options.get("lights", "auto")
has_lights = any(obj.type == "LIGHT" and not obj.hide_render for obj in view_layer.objects)
if lights is True or (lights == "auto" and not has_lights):
    laravel_blender.place_thumbnail_lights(scene, corners, float(options.get("azimuth", 35)), create=True)

if scene.world is None or options.get("world_color") is not None:
    world = scene.world or bpy.data.worlds.new("LaravelBlenderWorld")
    scene.world = world
    color = options.get("world_color") or [0.3, 0.3, 0.3]
    world.use_nodes = True
    background = next((node for node in world.node_tree.nodes if node.type == "BACKGROUND"), None)
    if background is None:
        background = world.node_tree.nodes.new("ShaderNodeBackground")
        world_output = next((node for node in world.node_tree.nodes if node.type == "OUTPUT_WORLD"), None)
        if world_output is None:
            world_output = world.node_tree.nodes.new("ShaderNodeOutputWorld")
        world.node_tree.links.new(background.outputs["Background"], world_output.inputs["Surface"])
    background.inputs["Color"].default_value = (color[0], color[1], color[2], 1.0)
    background.inputs["Strength"].default_value = 1.0
    world.color = color[:3]
