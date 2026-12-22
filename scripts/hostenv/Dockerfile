# Host-library image for the bundled tmux test (tests/e2e/tmux-ncurses.sh).
#
# The dev image (Debian bookworm: glibc 2.36, ncurses 6.4-20221231) is older
# than the Unraid hosts the plugin supports: it cannot run the pinned Slackware
# tmux, which needs glibc 2.38, and its ncurses predates the 6.4-20230408
# change that made tmux 3.2a crash on Unraid (issue #22). Debian trixie has
# the same library generation as Unraid 7.x (glibc 2.41, ncurses 6.5,
# libevent 2.1), so the old pin's crash and the fix both show here, without
# any Unraid file.
#
# To update the base image digest:
#   docker pull debian:trixie-slim
#   docker inspect --format '{{index .RepoDigests 0}}' debian:trixie-slim
FROM debian:trixie-slim@sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979

# What install-tmux needs (bash, coreutils, curl, xz, util-linux), the shared
# library the Slackware tmux links beyond glibc and ncurses (libevent_core),
# socat to attach a client on a pty, and readelf to check the binary's needs.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
      bash ca-certificates curl xz-utils make util-linux bsdutils procps \
      libevent-core-2.1-7t64 socat binutils; \
    rm -rf /var/lib/apt/lists/*; \
    mkdir -p /tmp/home; \
    chmod 1777 /tmp/home
