# SPDX-FileCopyrightText: 2026 MAIZE SRL <info@maize.io>
# SPDX-License-Identifier: GPL-3.0-or-later
#
# These scripts run inside Blender and use its Python API (bpy), so they are
# licensed under the GNU GPL like Blender itself. See resources/scripts/LICENSE.

"""
Helpers shared by the laravel-blender Python scripts.

You can use them in your own scripts too:

    import sys, os
    sys.path.insert(0, "<path returned by Blender::scriptsPath()>")
    import laravel_blender

    laravel_blender.output({"hello": "world"})  # read it in PHP with $result->json()
"""

import base64
import json
import math
import os
import sys

import bpy

MARKER = "@@LARAVEL_BLENDER_JSON@@"


def arguments():
    """The arguments passed after `--` on the Blender command line."""
    return sys.argv[sys.argv.index("--") + 1:] if "--" in sys.argv else []


def output(data):
    """Send a JSON serializable value back to PHP (`BlenderResult::json()`)."""
    print(MARKER + json.dumps(data, default=str))
    sys.stdout.flush()


def operator(*candidates):
    """Return the first operator, among the given dotted names, available in this Blender version."""
    for path in candidates:
        module, name = path.split(".")
        group = getattr(bpy.ops, module, None)
        if group is None or not hasattr(group, name):
            continue
        op = getattr(group, name)
        try:
            op.get_rna_type()
        except (KeyError, AttributeError):
            continue
        return op
    raise RuntimeError("None of the operators %s is available in Blender %s." % (", ".join(candidates), bpy.app.version_string))


IMPORTERS = {
    ".obj": (("wm.obj_import", "import_scene.obj"), {}),
    ".fbx": (("import_scene.fbx",), {}),
    ".glb": (("import_scene.gltf",), {}),
    ".gltf": (("import_scene.gltf",), {}),
    ".stl": (("wm.stl_import", "import_mesh.stl"), {}),
    ".ply": (("wm.ply_import", "import_mesh.ply"), {}),
    ".usd": (("wm.usd_import",), {}),
    ".usda": (("wm.usd_import",), {}),
    ".usdc": (("wm.usd_import",), {}),
    ".usdz": (("wm.usd_import",), {}),
    ".abc": (("wm.alembic_import",), {}),
    ".dae": (("wm.collada_import",), {}),
    ".x3d": (("import_scene.x3d",), {}),
    ".wrl": (("import_scene.x3d",), {}),
}

EXPORTERS = {
    ".obj": (("wm.obj_export", "export_scene.obj"), {}),
    ".fbx": (("export_scene.fbx",), {}),
    ".glb": (("export_scene.gltf",), {"export_format": "GLB"}),
    ".gltf": (("export_scene.gltf",), {"export_format": "GLTF_SEPARATE"}),
    ".stl": (("wm.stl_export", "export_mesh.stl"), {}),
    ".ply": (("wm.ply_export", "export_mesh.ply"), {}),
    ".usd": (("wm.usd_export",), {}),
    ".usda": (("wm.usd_export",), {}),
    ".usdc": (("wm.usd_export",), {}),
    ".usdz": (("wm.usd_export",), {}),
    ".abc": (("wm.alembic_export",), {}),
    ".dae": (("wm.collada_export",), {}),
    ".x3d": (("export_scene.x3d",), {}),
}


def extension(path):
    return os.path.splitext(path)[1].lower()


def _run(table, kind, path, options):
    ext = extension(path)
    if ext not in table:
        raise RuntimeError("Unsupported %s format: %s" % (kind, ext or "(none)"))
    candidates, defaults = table[ext]
    kwargs = dict(defaults)
    kwargs.update(options or {})
    result = operator(*candidates)(filepath=path, **kwargs)
    if "FINISHED" not in result:
        raise RuntimeError("Unable to %s %s (%s)" % (kind, path, ", ".join(result)))


def load(path, options=None):
    """Open a .blend file, or import any supported format into an empty scene."""
    path = os.path.abspath(path)
    if extension(path) == ".blend":
        bpy.ops.wm.open_mainfile(filepath=path, load_ui=False)
        return
    bpy.ops.wm.read_factory_settings(use_empty=True)
    _run(IMPORTERS, "import", path, options)


def save(path, options=None):
    """Save as .blend, or export to any supported format."""
    path = os.path.abspath(path)
    os.makedirs(os.path.dirname(path) or ".", exist_ok=True)
    if extension(path) == ".blend":
        bpy.ops.wm.save_as_mainfile(filepath=path, **(options or {}))
        return
    _run(EXPORTERS, "export", path, options)


def decode(payload):
    """Decode a base64 encoded JSON payload (used to pass values from PHP without building Python code)."""
    return json.loads(base64.b64decode(payload).decode("utf-8"))


def scene(name=None):
    """The scene with the given name, or the context scene."""
    if not name:
        return bpy.context.scene
    found = bpy.data.scenes.get(name)
    if found is None:
        raise RuntimeError("Scene not found: %s" % name)
    return found


def engine_identifier(engine):
    """
    The identifier of a render engine in this Blender version: EEVEE is named
    BLENDER_EEVEE before 4.2 and since 5.0, BLENDER_EEVEE_NEXT from 4.2 up to 4.5.
    """
    if engine in ("BLENDER_EEVEE", "BLENDER_EEVEE_NEXT"):
        return "BLENDER_EEVEE_NEXT" if (4, 2) <= bpy.app.version[:2] < (5, 0) else "BLENDER_EEVEE"
    return engine


def warn(message):
    print("Warning: laravel-blender: %s" % message)
    sys.stdout.flush()


def denoising_available():
    """Whether Cycles can denoise on the CPU (OpenImageDenoise is missing from some distribution builds)."""
    try:
        import _cycles
    except ImportError:
        return False
    return bool(getattr(_cycles, "with_openimagedenoise", False))


def set_denoising(target, enabled):
    """Enable or disable Cycles denoising, keeping it disabled when it is not available."""
    cycles = getattr(target, "cycles", None)
    if cycles is None:
        return
    if enabled and not denoising_available():
        warn("denoising is not available in this Blender build, it has been disabled")
        enabled = False
    cycles.use_denoising = enabled


def use_alpha(target):
    """Store the alpha channel, when the output format supports it."""
    try:
        target.render.image_settings.color_mode = "RGBA"
    except TypeError:
        pass


def apply_render_settings(settings=None, **kwargs):
    """
    Apply render settings to a scene, given as a dict and/or keyword arguments:
    scene, resolution [x, y, percentage], samples, camera, transparent,
    denoise, quality, view_transform, look. Missing or None values are left untouched.
    """
    settings = dict(settings or {}, **kwargs)
    target = scene(settings.get("scene"))
    render = target.render

    if settings.get("resolution") is not None:
        render.resolution_x, render.resolution_y, render.resolution_percentage = settings["resolution"]

    if settings.get("samples") is not None:
        samples = int(settings["samples"])
        if getattr(target, "cycles", None) is not None:
            target.cycles.samples = samples
        if hasattr(target.eevee, "taa_render_samples"):
            target.eevee.taa_render_samples = samples

    if settings.get("camera") is not None:
        camera = bpy.data.objects.get(settings["camera"])
        if camera is None or camera.type != "CAMERA":
            raise RuntimeError("Camera not found: %s" % settings["camera"])
        target.camera = camera

    if settings.get("transparent") is not None:
        render.film_transparent = bool(settings["transparent"])
        if render.film_transparent:
            use_alpha(target)

    if settings.get("denoise") is not None:
        set_denoising(target, bool(settings["denoise"]))

    if settings.get("quality") is not None:
        render.image_settings.quality = int(settings["quality"])

    if settings.get("view_transform") is not None:
        target.view_settings.view_transform = settings["view_transform"]

    if settings.get("look") is not None:
        target.view_settings.look = settings["look"]

    return target


GEOMETRY = {"MESH", "CURVE", "SURFACE", "META", "FONT", "CURVES", "POINTCLOUD", "VOLUME"}

THUMBNAIL_LIGHTS = ("LaravelBlenderKeyLight", "LaravelBlenderFillLight")


def visible_corners():
    """The world space corners of the bounding boxes of the visible geometry of the view layer."""
    from mathutils import Vector

    view_layer = bpy.context.view_layer
    view_layer.update()
    objects = [
        obj for obj in view_layer.objects
        if obj.type in GEOMETRY and not obj.hide_render and obj.visible_get(view_layer=view_layer)
    ]
    if not objects:
        raise RuntimeError("The file has no visible objects to render.")
    return [obj.matrix_world @ Vector(corner) for obj in objects for corner in obj.bound_box]


def bounds(corners):
    """The center and the radius of the box enclosing the given points."""
    from mathutils import Vector

    low = Vector(tuple(min(corner[i] for corner in corners) for i in range(3)))
    high = Vector(tuple(max(corner[i] for corner in corners) for i in range(3)))
    return (low + high) / 2, max((high - low).length / 2, 1e-6)


def direction(elevation, azimuth):
    """Unit vector from the center towards a point of view: azimuth 0 is the front (-Y), elevation 90 the top (degrees)."""
    from mathutils import Vector

    elevation = math.radians(float(elevation))
    azimuth = math.radians(float(azimuth))
    return Vector((
        math.sin(azimuth) * math.cos(elevation),
        -math.cos(azimuth) * math.cos(elevation),
        math.sin(elevation),
    ))


def frame_camera(camera, corners, elevation, azimuth, margin, lens=None):
    """Point the camera at the points from the given angles and move it to fit them, keeping a margin (fraction of the image)."""
    center, radius = bounds(corners)
    if lens is not None:
        camera.data.lens = float(lens)
    camera.data.clip_start = radius / 1000
    camera.data.clip_end = radius * 1000
    camera.rotation_mode = "QUATERNION"
    camera.rotation_quaternion = (-direction(elevation, azimuth)).to_track_quat("-Z", "Y")

    margin = min(max(float(margin), 0.0), 0.45)
    scale = 1 / (1 - 2 * margin)
    fit = [component for corner in corners for component in center + (corner - center) * scale]
    bpy.context.view_layer.update()
    location, _ = camera.camera_fit_coords(bpy.context.evaluated_depsgraph_get(), fit)
    camera.location = location


def place_thumbnail_lights(target, corners, azimuth, create=False):
    """Place the key and fill lights of the thumbnails around the points, following the camera azimuth (degrees)."""
    center, radius = bounds(corners)
    lights = (
        (THUMBNAIL_LIGHTS[0], 4.0, 50, azimuth - 40, 10),
        (THUMBNAIL_LIGHTS[1], 1.5, 20, azimuth + 70, 20),
    )
    for name, energy, elevation, light_azimuth, size in lights:
        light = bpy.data.objects.get(name)
        if light is None:
            if not create:
                continue
            light_data = bpy.data.lights.new(name, "SUN")
            light_data.energy = energy
            light_data.angle = math.radians(size)
            light = bpy.data.objects.new(name, light_data)
            target.collection.objects.link(light)
        towards = direction(elevation, light_azimuth)
        light.location = center + towards * radius * 4
        light.rotation_mode = "QUATERNION"
        light.rotation_quaternion = (-towards).to_track_quat("-Z", "Y")


def set_world_color(target, color, strength=1.0):
    """Light the scene with a uniform background color ([r, g, b]), creating the world when the scene has none."""
    background = _world_background(target)
    background.inputs["Color"].default_value = (color[0], color[1], color[2], 1.0)
    background.inputs["Strength"].default_value = float(strength)
    target.world.color = color[:3]


def set_world_environment(target, path, strength=1.0, rotation=0.0):
    """Light the scene with an environment image (HDRI), rotated around the vertical axis by `rotation` degrees."""
    path = os.path.abspath(path)
    if not os.path.isfile(path):
        raise RuntimeError("Environment image not found: %s" % path)
    background = _world_background(target)
    nodes = target.world.node_tree.nodes
    links = target.world.node_tree.links
    environment = nodes.new("ShaderNodeTexEnvironment")
    environment.image = bpy.data.images.load(path, check_existing=True)
    mapping = nodes.new("ShaderNodeMapping")
    mapping.inputs["Rotation"].default_value[2] = math.radians(float(rotation))
    coordinates = nodes.new("ShaderNodeTexCoord")
    links.new(coordinates.outputs["Generated"], mapping.inputs["Vector"])
    links.new(mapping.outputs["Vector"], environment.inputs["Vector"])
    links.new(environment.outputs["Color"], background.inputs["Color"])
    background.inputs["Strength"].default_value = float(strength)


def _world_background(target):
    """The Background node of the world of the scene, creating the world and the node when needed."""
    if target.world is None:
        target.world = bpy.data.worlds.new("LaravelBlenderWorld")
    world = target.world
    world.use_nodes = True
    nodes = world.node_tree.nodes
    background = next((node for node in nodes if node.type == "BACKGROUND"), None)
    if background is None:
        background = nodes.new("ShaderNodeBackground")
        world_output = next((node for node in nodes if node.type == "OUTPUT_WORLD"), None)
        if world_output is None:
            world_output = nodes.new("ShaderNodeOutputWorld")
        world.node_tree.links.new(background.outputs["Background"], world_output.inputs["Surface"])
    else:
        # Drop whatever drives the color (e.g. a previous environment image), so the new value is used.
        for link in list(background.inputs["Color"].links):
            world.node_tree.links.remove(link)
    return background


def _object(name, kind=None):
    obj = bpy.data.objects.get(name)
    if obj is None or (kind is not None and obj.type != kind):
        raise RuntimeError("%s not found: %s" % ((kind or "object").capitalize(), name))
    return obj


def _material(name):
    material = bpy.data.materials.get(name)
    if material is None:
        raise RuntimeError("Material not found: %s" % name)
    return material


def _look_at(obj, target):
    from mathutils import Vector

    towards = Vector(target) - obj.location
    if towards.length > 0:
        obj.rotation_mode = "QUATERNION"
        obj.rotation_quaternion = towards.to_track_quat("-Z", "Y")


LIGHT_ENERGY = {"SUN": 3.0, "POINT": 1000.0, "SPOT": 1000.0, "AREA": 1000.0}


def apply_scene_overrides(overrides, scene_name=None):
    """
    Apply changes to the lights, the world and the materials of a scene, in order.
    Each override is a dict with an "action" and its values:

        background    color [r, g, b], strength
        environment   path, strength, rotation (degrees around the vertical axis)
        light         name, energy, color [r, g, b]: change an existing light
        add_light     type (SUN, POINT, SPOT, AREA), location [x, y, z], target [x, y, z], energy, color, size, name
        hide_lights   hide every light from the render
        material      name, color [r, g, b, a]: base color of the material
        assign        object, material: use the material for every slot of the object
    """
    target = scene(scene_name)

    for override in overrides:
        action = override.get("action")

        if action == "background":
            set_world_color(target, override["color"], override.get("strength", 1.0))

        elif action == "environment":
            set_world_environment(target, override["path"], override.get("strength", 1.0), override.get("rotation", 0.0))

        elif action == "light":
            light = _object(override["name"], "LIGHT").data
            if override.get("energy") is not None:
                light.energy = float(override["energy"])
            if override.get("color") is not None:
                light.color = override["color"][:3]

        elif action == "add_light":
            kind = override.get("type", "POINT")
            name = override.get("name") or "LaravelBlender%sLight" % kind.capitalize()
            light_data = bpy.data.lights.new(name, kind)
            light_data.energy = float(override["energy"]) if override.get("energy") is not None else LIGHT_ENERGY[kind]
            if override.get("color") is not None:
                light_data.color = override["color"][:3]
            if override.get("size") is not None:
                if kind == "SUN":
                    light_data.angle = math.radians(float(override["size"]))
                elif kind == "AREA":
                    light_data.size = float(override["size"])
                else:
                    light_data.shadow_soft_size = float(override["size"])
            light = bpy.data.objects.new(name, light_data)
            target.collection.objects.link(light)
            light.location = override.get("location") or (4.0, -4.0, 6.0)
            _look_at(light, override.get("target") or (0.0, 0.0, 0.0))

        elif action == "hide_lights":
            for obj in target.objects:
                if obj.type == "LIGHT":
                    obj.hide_render = True

        elif action == "material":
            material = _material(override["name"])
            color = list(override["color"]) + [1.0] * (4 - len(override["color"]))
            material.diffuse_color = color
            if material.use_nodes and material.node_tree is not None:
                for node in material.node_tree.nodes:
                    if node.type == "BSDF_PRINCIPLED":
                        node.inputs["Base Color"].default_value = color
                        node.inputs["Alpha"].default_value = color[3]

        elif action == "assign":
            obj = _object(override["object"])
            material = _material(override["material"])
            if obj.data is None or not hasattr(obj.data, "materials"):
                raise RuntimeError("The object %s can not have materials." % obj.name)
            if len(obj.material_slots) == 0:
                obj.data.materials.append(material)
            for slot in obj.material_slots:
                slot.material = material

        else:
            raise RuntimeError("Unknown scene override: %s" % action)

    return target


IMAGE_FORMATS = {
    ".png": "PNG",
    ".jpg": "JPEG",
    ".jpeg": "JPEG",
    ".webp": "WEBP",
    ".bmp": "BMP",
    ".tga": "TARGA",
    ".tif": "TIFF",
    ".tiff": "TIFF",
    ".exr": "OPEN_EXR",
    ".hdr": "HDR",
    ".jp2": "JPEG2000",
}


def render_still(path, scene_name=None):
    """
    Render the current frame and save it to exactly `path` (no frame number
    is added). The image format is guessed from the extension, when known.
    """
    info = _render_image(path, scene(scene_name))
    output(info)
    return info["output"]


def render_views(views, scene_name=None):
    """
    Render the scene from several points of view, each one saved to exactly its path:
    the camera of the scene is framed on the visible objects for every view, and the
    lights of the thumbnails (if any) follow it. Each view is a dict with path,
    elevation, azimuth, margin, lens and transparent (degrees, fraction of the image, millimeters).
    """
    target = scene(scene_name)
    camera = target.camera
    if camera is None:
        raise RuntimeError("The scene %s has no camera." % target.name)
    corners = visible_corners()

    outputs = []
    for view in views:
        frame_camera(camera, corners, view["elevation"], view["azimuth"], view["margin"], view.get("lens"))
        place_thumbnail_lights(target, corners, float(view["azimuth"]))
        if view.get("transparent") is not None:
            target.render.film_transparent = bool(view["transparent"])
        info = _render_image(view["path"], target)
        info.update(elevation=view["elevation"], azimuth=view["azimuth"])
        outputs.append(info)

    output({"outputs": outputs})
    return [info["output"] for info in outputs]


def _render_image(path, target):
    """Render the current frame of the scene into exactly `path` and describe the image."""
    path = os.path.abspath(path)
    image_settings = target.render.image_settings
    file_format = IMAGE_FORMATS.get(extension(path))
    if file_format is not None and image_settings.file_format != file_format:
        image_settings.file_format = file_format
    if target.render.film_transparent:
        use_alpha(target)

    os.makedirs(os.path.dirname(path) or ".", exist_ok=True)
    # Blender 5 prints no status line when rendering from Python: report the frame for the progress parser.
    print("Fra:%d | laravel-blender | Rendering %s" % (target.frame_current, os.path.basename(path)))
    sys.stdout.flush()
    result = bpy.ops.render.render(scene=target.name)
    if "FINISHED" not in result:
        raise RuntimeError("Unable to render the scene %s (%s)" % (target.name, ", ".join(result)))
    bpy.data.images["Render Result"].save_render(filepath=path, scene=target)

    percentage = target.render.resolution_percentage / 100
    print("Saved: '%s'" % path)
    sys.stdout.flush()
    return {
        "output": path,
        "scene": target.name,
        "frame": target.frame_current,
        "width": int(target.render.resolution_x * percentage),
        "height": int(target.render.resolution_y * percentage),
    }


# Container and default codec of the video formats, by extension.
VIDEO_FORMATS = {
    ".mp4": ("MPEG4", "H264"),
    ".mkv": ("MKV", "H264"),
    ".mov": ("QUICKTIME", "H264"),
    ".webm": ("WEBM", "WEBM"),
    ".ogv": ("OGG", "THEORA"),
    ".avi": ("AVI", "MPEG4"),
}


def render_video(path, scene_name=None, codec=None, fps=None, quality=None, start=None, end=None, step=None):
    """
    Render the animation of a scene into a single video file, saved to exactly `path`.
    The container is guessed from the extension (mp4, mkv, mov, webm, ogv, avi), the codec
    defaults to the usual one of the container. Missing or None values keep the scene settings.
    """
    path = os.path.abspath(path)
    ext = extension(path)
    if ext not in VIDEO_FORMATS:
        raise RuntimeError("Unsupported video format: %s" % (ext or "(none)"))
    container, default_codec = VIDEO_FORMATS[ext]

    target = scene(scene_name)
    render = target.render
    image_settings = render.image_settings
    # Blender 5 groups the output formats by media type: video formats are listed only for VIDEO.
    if hasattr(image_settings, "media_type"):
        image_settings.media_type = "VIDEO"
    image_settings.file_format = "FFMPEG"
    render.ffmpeg.format = container
    render.ffmpeg.codec = codec or default_codec
    if quality is not None:
        render.ffmpeg.constant_rate_factor = quality
    if fps is not None:
        render.fps = int(fps)
        render.fps_base = 1.0
    if start is not None:
        target.frame_start = int(start)
    if end is not None:
        target.frame_end = int(end)
    if step is not None:
        target.frame_step = int(step)
    if target.frame_end < target.frame_start:
        raise RuntimeError("The last frame (%d) comes before the first one (%d)." % (target.frame_end, target.frame_start))
    if render.film_transparent:
        use_alpha(target)

    # The extension is already in the path: Blender keeps it as it is, without adding the frame range.
    render.filepath = path
    render.use_file_extension = True

    os.makedirs(os.path.dirname(path) or ".", exist_ok=True)
    result = bpy.ops.render.render(animation=True, scene=target.name)
    if "FINISHED" not in result:
        raise RuntimeError("Unable to render the scene %s (%s)" % (target.name, ", ".join(result)))
    if not os.path.isfile(path):
        raise RuntimeError("Blender did not write the video %s: is FFmpeg available in this build?" % path)

    percentage = render.resolution_percentage / 100
    print("Saved: '%s'" % path)
    output({
        "output": path,
        "scene": target.name,
        "frame_start": target.frame_start,
        "frame_end": target.frame_end,
        "frame_step": target.frame_step,
        "frames": len(range(target.frame_start, target.frame_end + 1, target.frame_step)),
        "fps": render.fps / render.fps_base,
        "container": render.ffmpeg.format,
        "codec": render.ffmpeg.codec,
        "width": int(render.resolution_x * percentage),
        "height": int(render.resolution_y * percentage),
    })
    return path
