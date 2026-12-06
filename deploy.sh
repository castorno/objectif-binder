#!/usr/bin/env bash
# Deploys the production image the CI published, on the server, from a clone
# of this repository. See docs/deployment.md.
#
#   ./deploy.sh                    # the latest image built from main
#   IMAGE_TAG=<commit> ./deploy.sh # an earlier one, to roll back
#
# Settings and secrets are read from .env.prod.local, next to this script,
# never committed.

set -euo pipefail

# Everything runs from a function: "git pull" may rewrite this file while
# bash is still reading it.
main() {
    local root env_file
    root="$(cd "$(dirname "$0")" && pwd)"
    env_file="$root/.env.prod.local"

    if [[ ! -f "$env_file" ]]; then
        echo "Missing $env_file: see docs/deployment.md." >&2
        exit 1
    fi

    # The compose files may have changed along with the image.
    git -C "$root" pull --ff-only

    compose() {
        # A fixed project name: it prefixes the volumes, which hold the data.
        docker compose --project-name objectif-binder \
            --project-directory "$root/backend" --env-file "$env_file" \
            -f "$root/backend/compose.yaml" -f "$root/backend/compose.prod.yaml" "$@"
    }

    compose pull
    # --no-build: the server runs what the CI built and tested, never its own build.
    compose up -d --no-build --wait
    # Images no longer tagged (the previous "latest"): an earlier version
    # can still be pulled from the registry by its commit.
    docker image prune -f

    compose ps
}

main "$@"
