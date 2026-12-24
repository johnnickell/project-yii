#!/usr/bin/env sh
set -eu

output=${PROJECT_YII_RUNTIME_OUTPUT:?Start with fight-project to select the output directory}
mkdir -p var/cache var/preview-identity var/worktrees "$output/coverage" "$output/reports"
user=${FIGHT_AGENT_OS_DEFAULT_USER:?Start with fight-project to select the host UID and GID}
export FIGHT_UID=${user%:*} FIGHT_GID=${user#*:}
# Match the FPM image's non-root account to the host that owns the bind mounts.
export BUILDX_NO_DEFAULT_ATTESTATIONS=1
exec "$@" build --pull
