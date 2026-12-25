#!/bin/bash
# Print the tag to publish the image under: the highest version tag of the
# form v1.2.3 in the history of the current commit, or "alpha" if none.
set -euo pipefail
tags=$(git tag --merged HEAD --sort=-version:refname)
grep -m1 -xE 'v[0-9]+\.[0-9]+\.[0-9]+' <<< "$tags" || echo alpha
