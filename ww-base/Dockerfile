# syntax=docker/dockerfile:1.7
#
# ww-base — the command image: what a command container is made of.
#
# The broker gives a command a container; this is what that container is built
# of — a general-purpose toolbase rather than an application image, because the
# command is arbitrary by design (`npm test`, `git clone`, a compiler, a Python
# script, `find /workspace -name '*.tmp' -delete`) and the point is that all of
# those are possible without any of them being privileged.
#
# Debian trixie-slim — the same release family as the broker image
# (dunglas/frankenphp:1-php8.5-trixie), so the two images' libc and packaging
# assumptions match. Not Alpine: the tooling a session reaches for (Python
# wheels, prebuilt binaries, git's helpers) assumes glibc far more often than
# it assumes musl.
#
# Three things in here are load-bearing rather than convenient.
#
# 1. **/workspace ships owned by uid 1000:gid 1000.** Commands run as
#    1000:1000 and the root filesystem is read-only, so nothing inside a
#    container can chown anything. A fresh workspace volume becomes writable
#    because the daemon populates it: on first mount the empty volume receives
#    the image's /workspace and, in the same pass, its ownership (containerd's
#    fs.copyFileInfo chowns the destination to match the source; read at moby
#    master — daemon/create_unix.go -> daemon/container/container_unix.go ->
#    continuity/fs/copy.go). Ship /workspace root-owned and every session's
#    first command fails to write with a permission error that looks like a
#    broker bug. ww-base/smoke.sh asserts the whole chain against a daemon;
#    tests/Unit/Image/CommandImageTest.php keeps this file honest without one.
#
# 2. **No default command.** debian:trixie-slim carries Cmd: ["bash"], and
#    inheriting that would make a bare `docker run <image>` start a shell
#    nobody asked for. The empty-array forms below clear both defaults, so a
#    bare `docker create` is refused ("no command specified") rather than
#    quietly doing something.
#
# 3. **The passwd entry's home names /workspace.** The image sets no HOME — the
#    environment a command gets is the broker's, not the image's — but the
#    runtime will not leave it absent: runc derives HOME from the container's
#    passwd entry whenever the environment carries none (v1.1–v1.2 in
#    libcontainer/init_linux.go; v1.3+ in libcontainer/env.go, prepareEnv;
#    "/" when the lookup fails). So the choice left to this file is the
#    *value*, and it is load-bearing twice over: "/home/user" is a read-only
#    path under the production shape, so every $HOME write (git config
#    --global, ssh known_hosts, pip's cache) would die on it — while
#    "/workspace" is the one directory a command may write, and the one whose
#    contents persist.
#
# Deliberately absent: sudo (capabilities are dropped to ALL and
# no-new-privileges is set before anything runs — a setuid helper would gain
# nothing), an editor and a pager (a captured output channel is not a
# terminal; PLAN.md §5.1), a compiler toolchain, any runtime beyond Python, and
# — absolutely — any daemon credential or Docker socket path.
#
# A session that needs more derives a private tag it is free to abuse; the
# shared base stays clean (PLAN.md §6.1 — the designed safety valve).
#
# Published by the same bake run as the broker (docker-bake.hcl, target
# `base`) as a suffixed tag of the same repository — the convention
# task-weaver uses for its second runtime role:
#   digitaladapt/work-warp:develop-base        (pushes to main)
#   digitaladapt/work-warp:latest-base         (releases, plus :<version>-base)

FROM debian:trixie-slim

# UTF-8 by default rather than the C locale's ASCII-only guesswork; C.UTF-8 is
# built into glibc, so this costs no locales package and no generation step.
ENV LANG=C.UTF-8

# The toolset — what a session reaches for on day one, not a kitchen sink:
#
#   ca-certificates curl wget openssl   reaching anything at all (only when a
#                                       command opts into its session network
#                                       — the broker's default is `none`) and
#                                       the TLS roots to do it safely
#   git openssh-client                  the ordinary unit of work
#   jq less file rsync                  reading, paging, moving
#   unzip zip zstd xz-utils bzip2       the archive family
#       tar gzip
#   make patch diffutils                building and editing without an editor
#   python3 python3-venv                one scripting language, complete: the
#                                       full standard library (ssl, sqlite3,
#                                       ctypes, http) and a way to make a
#                                       venv — because PEP 668 blocks system
#                                       pip, and the error it prints names a
#                                       tool this image would otherwise be
#                                       missing
#   php8.5-cli php8.5-mbstring php8.5-intl php8.5-xml php8.5-sqlite3
#       php8.5-curl php8.5-zip            a second scripting language — the one
#                                       the sibling projects are written in.
#                                       The extension set is the union of the
#                                       ext-* platform requirements across the
#                                       workspace's PHP repos (verified from
#                                       their composer.json files): ctype,
#                                       iconv, mbstring, intl, dom, filter,
#                                       json, libxml, xmlwriter, pdo, curl,
#                                       zip. Composer comes from the official
#                                       phar, pinned and checksum-verified —
#                                       Debian's composer package drags in a
#                                       meta-stack and an unpinned bootstrap is
#                                       a supply-chain hole.
#   iproute2 bind9-dnsutils iputils-ping  network diagnosis for the session
#       netcat-openbsd traceroute       network, when a command is allowed on
#                                       it — ping and dig say a host answers;
#                                       nc and traceroute say a port does,
#                                       and where the path stops answering
#   procps coreutils findutils          process and file inspection
#       grep sed gawk psmisc lsof        lsof: which process holds a file;
#                                       psmisc: pkill, pstree, fuser
#   sqlite3                             reading a SQLite database from a shell,
#                                       as jq reads JSON — the python3 module
#                                       reads one from a script; this reads one
#                                       from a command line
#   bash bash-completion                a real shell for scripts
#   bc xxd                              arithmetic and byte-level inspection
#
# apt versions are deliberately not pinned (hadolint DL3008): this tag is meant
# to move with trixie's security updates, and a pin nobody bumps carries a
# known vulnerability for the rest of its life.
# hadolint ignore=DL3008
#
# PHP 8.5 comes from the Sury repository (packages.sury.org, the long-
# running Debian PHP packaging project): trixie itself ships 8.4, and every
# PHP repo in the workspace pins "php: ^8.5" with config.platform 8.5.0, so a
# 8.4 CLI passes `composer install` but fails every platform check. The key is
# fetched over TLS at build time and bound with signed-by; the php8.5-* package
# names are verified against the repo's trixie main listing.
# Bootstrap first: debian:trixie-slim ships neither curl nor ca-certificates,
# so the key fetch below cannot use tools this image does not have yet. A
# minimal pre-step installs only what is needed to reach the Sury repository
# over TLS; the main block then installs the full toolset with the repo
# already enabled.
RUN set -eux; \
    apt-get update \
    && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
    && rm -rf /var/lib/apt/lists/*

RUN set -eux; \
    keyring=/usr/share/keyrings/sury-php.gpg; \
    curl -fsSL https://packages.sury.org/php/apt.gpg -o "$keyring"; \
    echo "deb [signed-by=$keyring] https://packages.sury.org/php/ trixie main" \
        > /etc/apt/sources.list.d/sury-php.list; \
    apt-get update \
    && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        wget \
        openssl \
        git \
        openssh-client \
        jq \
        less \
        file \
        rsync \
        unzip \
        zip \
        zstd \
        xz-utils \
        bzip2 \
        tar \
        gzip \
        make \
        patch \
        diffutils \
        python3 \
        python3-venv \
        php8.5-cli \
        php8.5-mbstring \
        php8.5-intl \
        php8.5-xml \
        php8.5-sqlite3 \
        php8.5-curl \
        php8.5-zip \
        sqlite3 \
        iproute2 \
        bind9-dnsutils \
        iputils-ping \
        netcat-openbsd \
        traceroute \
        procps \
        coreutils \
        findutils \
        grep \
        sed \
        gawk \
        psmisc \
        lsof \
        bash \
        bash-completion \
        bc \
        xxd \
    && rm -rf /var/lib/apt/lists/*

# Composer, pinned by version AND by checksum before it is allowed to run.
# An unpinned toolchain bootstrap is a supply-chain hole in an image whose
# whole point is reproducibility; fetching the checksum from the same server
# as the phar would only prove TLS, not integrity. So the expected sha256 is
# baked in here — it is the value getcomposer.org publishes for 2.11.1 in
# its manual-download listing — and a mismatch fails the build. Bumping the
# version means bumping the checksum in the same commit, deliberately.
ARG COMPOSER_VERSION=2.11.1
ARG COMPOSER_SHA256=6f1b891e1d4927d62740276c540fb490e47689e19e102c49e8da849794882f8c
RUN curl -fsSL -o /tmp/composer.phar https://getcomposer.org/download/${COMPOSER_VERSION}/composer.phar \
    && echo "${COMPOSER_SHA256}  /tmp/composer.phar" | sha256sum -c - \
    && install -m 0755 /tmp/composer.phar /usr/local/bin/composer \
    && rm -f /tmp/composer.phar

# uid 1000:gid 1000 — the number the broker passes explicitly as the
# container's User (App\Docker\Limits), and the number that owns the workspace
# volume; numeric on purpose, because a name would depend on this image having
# a user with that name while the volume is owned by a number.
#
# `--home-dir /workspace` is load-bearing, not cosmetic (item 3): the runtime
# derives HOME from this entry when the environment carries none, so it must
# name the one directory a command can write.
#
# `install -d` rather than mkdir+chown: one command that creates the directory
# already owned, so there is no window in which it exists as root.
RUN groupadd --gid 1000 user \
    && useradd --uid 1000 --gid 1000 --no-log-init \
        --home-dir /workspace --shell /bin/bash user \
    && install -d -o 1000 -g 1000 -m 0755 /workspace

# HOME is not set here, deliberately: the broker passes the environment
# (per request), and enlarging it is a broker decision, not an image one. What
# the runtime adds on its own is derived from the passwd entry above — which
# is why that entry names /workspace (item 3): a command's `git config
# --global` or ssh `known_hosts` write lands somewhere writable without a
# session exporting anything, and persists in the volume. A caller that wants
# a different HOME passes one in the request's env; the runtime keeps a value
# that is already set, so the caller wins (see ww-base/README.md).

# The safe default for hand runs; the broker passes User explicitly on every
# create, so this changes nothing in production — it just means the naive
# `docker run <image>` cannot land as root.
USER 1000:1000

# Sensible cwd for hand runs; the broker sets WorkingDir from the request
# (default /workspace), so this is only the fallback.
WORKDIR /workspace

# Clear the base image's defaults. ENTRYPOINT is already empty in
# debian:trixie-slim, but its Cmd is ["bash"] — inherit that and a bare
# `docker run` starts a shell nobody asked for, which is exactly the silent
# behaviour this design removes. The empty-array form parses to an empty value
# (buildkit's frontend, dockerfile/1.7: `CMD []` leaves Cmd: []), and
# ww-base/smoke.sh asserts the resulting refusal behaviourally.
ENTRYPOINT []
CMD []
