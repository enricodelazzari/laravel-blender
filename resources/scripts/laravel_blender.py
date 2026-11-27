"""
Helpers shared by the laravel-blender Python scripts.

You can use them in your own scripts too:

    import sys, os
    sys.path.insert(0, "<path returned by Blender::scriptsPath()>")
    import laravel_blender

    laravel_blender.output({"hello": "world"})  # read it in PHP with $result->json()
"""

import json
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
