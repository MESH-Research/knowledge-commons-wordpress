#!/usr/bin/env python3
"""Render an ECS task definition template for one specific build.

Usage: render-task-definition.py <template> <branch> <build_tag>

The files in config/<branch>/task-definition* are templates. They name their
images by the branch's floating tag (commons-wordpress-app:staging), which
moves every time that branch builds. This prints the definition CI registers
for a single build, as JSON for
`aws ecs register-task-definition --cli-input-json`:

- every image on the branch tag is pinned to the build tag instead
  (commons-wordpress-app:staging-v2.0.0-abc1234), so the revision always runs
  the commit it was built from;
- a "release" tag identifies the build in a form ECS names also accept,
  <branch>-<role>-<version>-<sha> with dots as hyphens
  (staging-app-v2-0-0-abc1234). The role is the last part of the family
  (commons-wordpress-staging-app -> app).

Images on any other tag, and everything else in the template, pass through
untouched. A template with no image on the branch tag is an error: there
would be nothing tying the registered definition to the build.

Exit status: 0 on success, 64 for bad usage, 65 for a template that cannot
be rendered, 66 when the template cannot be read.
"""

import json
import sys

EX_USAGE = 64
EX_DATAERR = 65
EX_NOINPUT = 66

RELEASE_TAG_KEY = "release"


class TemplateError(Exception):
    """The template cannot be rendered for this build."""


def pin_image(image, branch, build_tag):
    """Return the image with its tag swapped for build_tag if it is on the branch tag."""
    # Only the last path component can carry a tag; a colon earlier on is a
    # registry port (registry.example:5000/app).
    path, slash, name = image.rpartition("/")
    if "@" in name:
        return image
    repository, colon, tag = name.rpartition(":")
    if not colon or tag != branch:
        return image
    return f"{path}{slash}{repository}:{build_tag}"


def release_name(family, branch, build_tag):
    """<branch>-<role>-<version>-<sha>, with dots replaced by hyphens."""
    role = family.rsplit("-", 1)[-1]
    # Non-main build tags already start with the branch; main's do not.
    build = build_tag.removeprefix(f"{branch}-")
    return f"{branch}-{role}-{build}".replace(".", "-")


def render(template, branch, build_tag):
    """Return the task definition to register for this build."""
    if not isinstance(template, dict):
        raise TemplateError("template is not a JSON object")

    family = template.get("family")
    if not isinstance(family, str) or not family:
        raise TemplateError("template has no family")

    containers = template.get("containerDefinitions")
    if not isinstance(containers, list):
        raise TemplateError("template has no containerDefinitions")

    rendered = dict(template)

    pinned = 0
    rendered_containers = []
    for container in containers:
        container = dict(container)
        image = container.get("image")
        if isinstance(image, str):
            container["image"] = pin_image(image, branch, build_tag)
            pinned += container["image"] != image
        rendered_containers.append(container)
    if not pinned:
        raise TemplateError(f"no container image uses the '{branch}' tag, so there is nothing to pin")
    rendered["containerDefinitions"] = rendered_containers

    tags = [tag for tag in template.get("tags") or [] if tag.get("key") != RELEASE_TAG_KEY]
    tags.append({"key": RELEASE_TAG_KEY, "value": release_name(family, branch, build_tag)})
    rendered["tags"] = tags

    return rendered


def main(argv):
    if len(argv) != 4 or not all(argv[1:]):
        print(f"usage: {argv[0]} <template> <branch> <build_tag>", file=sys.stderr)
        return EX_USAGE
    path, branch, build_tag = argv[1:]

    try:
        with open(path, encoding="utf-8") as handle:
            raw = handle.read()
    except OSError as error:
        print(f"{path}: {error.strerror}", file=sys.stderr)
        return EX_NOINPUT

    try:
        rendered = render(json.loads(raw), branch, build_tag)
    except (json.JSONDecodeError, TemplateError) as error:
        print(f"{path}: {error}", file=sys.stderr)
        return EX_DATAERR

    json.dump(rendered, sys.stdout, indent=2)
    sys.stdout.write("\n")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
