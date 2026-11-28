# SPDX-FileCopyrightText: 2026 MAIZE SRL <info@maize.io>
# SPDX-License-Identifier: GPL-3.0-or-later
#
# These scripts run inside Blender and use its Python API (bpy), so they are
# licensed under the GNU GPL like Blender itself. See resources/scripts/LICENSE.

"""
laravel-blender: prepare a scene to render a thumbnail of a 3D file.

It loads the file, adds a camera framing all the visible objects and, when
the scene has none, some lights. The render itself is done by the next steps
of the command line (render settings, then `laravel_blender.render_still`).

Arguments (after `--`):
    --input PATH             file to import (omit it to use the .blend opened by Blender)
    --size PIXELS            width and height of the thumbnail
    --options JSON           elevation, azimuth, margin, lens, engine, lights, world_color, import_options
"""

import argparse
import json
import math
import os
import sys

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import bpy  # noqa: E402
import laravel_blender  # noqa: E402
from mathutils import Vector  # noqa: E402

GEOMETRY = {"MESH", "CURVE", "SURFACE", "META", "FONT", "CURVES", "POINTCLOUD", "VOLUME"}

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
view_layer.update()
objects = [
    obj for obj in view_layer.objects
    if obj.type in GEOMETRY and not obj.hide_render and obj.visible_get(view_layer=view_layer)
]
if not objects:
    raise RuntimeError("The file has no visible objects to render.")

corners = [obj.matrix_world @ Vector(corner) for obj in objects for corner in obj.bound_box]
low = Vector(tuple(min(corner[i] for corner in corners) for i in range(3)))
high = Vector(tuple(max(corner[i] for corner in corners) for i in range(3)))
center = (low + high) / 2
radius = max((high - low).length / 2, 1e-6)

# Camera looking at the center: azimuth 0 is the front view (-Y), elevation 90 the top view.
elevation = math.radians(float(options.get("elevation", 25)))
azimuth = math.radians(float(options.get("azimuth", 35)))
direction = Vector((
    math.sin(azimuth) * math.cos(elevation),
    -math.cos(azimuth) * math.cos(elevation),
    math.sin(elevation),
))

camera_data = bpy.data.cameras.new("LaravelBlenderThumbnailCamera")
camera_data.lens = float(options.get("lens", 50))
camera_data.sensor_fit = "AUTO"
camera_data.clip_start = radius / 1000
camera_data.clip_end = radius * 1000
camera = bpy.data.objects.new("LaravelBlenderThumbnailCamera", camera_data)
scene.collection.objects.link(camera)
camera.rotation_mode = "QUATERNION"
camera.rotation_quaternion = (-direction).to_track_quat("-Z", "Y")
scene.camera = camera

# Fit the bounding box corners, scaled around the center to keep a margin.
margin = min(max(float(options.get("margin", 0.08)), 0.0), 0.45)
scale = 1 / (1 - 2 * margin)
fit = [component for corner in corners for component in center + (corner - center) * scale]
view_layer.update()
location, _ = camera.camera_fit_coords(bpy.context.evaluated_depsgraph_get(), fit)
camera.location = location

# Lighting, only when the scene has none (or when forced).
lights = options.get("lights", "auto")
has_lights = any(obj.type == "LIGHT" and not obj.hide_render for obj in view_layer.objects)
if lights is True or (lights == "auto" and not has_lights):
    def add_light(name, kind, energy, elevation, azimuth, size):
        light_data = bpy.data.lights.new(name, kind)
        light_data.energy = energy
        if kind == "SUN":
            light_data.angle = math.radians(size)
        light = bpy.data.objects.new(name, light_data)
        scene.collection.objects.link(light)
        towards = Vector((
            math.sin(azimuth) * math.cos(elevation),
            -math.cos(azimuth) * math.cos(elevation),
            math.sin(elevation),
        ))
        light.location = center + towards * radius * 4
        light.rotation_mode = "QUATERNION"
        light.rotation_quaternion = (-towards).to_track_quat("-Z", "Y")

    add_light("LaravelBlenderKeyLight", "SUN", 4.0, math.radians(50), azimuth - math.radians(40), 10)
    add_light("LaravelBlenderFillLight", "SUN", 1.5, math.radians(20), azimuth + math.radians(70), 20)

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
