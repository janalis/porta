#!/bin/sh
# Installs the musl wrapper a Linux static PHP is built against, as static-php-cli's
# `doctor --auto-fix` does, so that its doctor finds it there and fetches nothing:
#
#   install-musl.sh <static-php-cli version>
#
# The doctor takes musl only from musl.libc.org. On 2026-12-19 GitHub's x86_64 runners could
# not connect to it three times running (other projects' CI reported the same from the 17th),
# and v0.2.5's Linux and Windows packages were not built. The same tarball is fetched here from
# whichever of its sources answers, held to its digest, patched and installed as the
# doctor would.
set -eu

spc_version=$1
name=musl-1.2.5
sum=a9a118bbe84d8764da0ea0d28b3ab3fae8477fc7e4085d90102b8596fc7c75e4

# Where the doctor looks: installed, there is nothing to do.
if [ -e "/lib/ld-musl-$(uname -m).so.1" ] && [ -e /usr/local/musl/lib/libc.a ]; then
    exit 0
fi
# A bare host has not the tools to build it: the doctor installs them before musl, so musl is
# left to the doctor there, as before.
for tool in gcc g++ make patch; do
    if ! command -v "$tool" > /dev/null 2>&1; then
        echo "install-musl: no $tool here; the doctor installs it, and musl after it"
        exit 0
    fi
done

work=$(mktemp -d)
cd "$work"

# musl.libc.org first, briefly: a mirror's copy is taken only with the same bytes.
for url in \
    "https://musl.libc.org/releases/$name.tar.gz" \
    "https://sources.buildroot.net/musl/$name.tar.gz" \
    "https://deb.debian.org/debian/pool/main/m/musl/musl_1.2.5.orig.tar.gz"; do
    if curl -fsSL --connect-timeout 20 --max-time 300 -o "$name.tar.gz" "$url" \
        && printf '%s  %s\n' "$sum" "$name.tar.gz" | shasum -a 256 -c - > /dev/null 2>&1; then
        echo "install-musl: $name from $url"
        break
    fi
    rm -f "$name.tar.gz"
done
[ -f "$name.tar.gz" ] || { echo "install-musl: no source gave $name.tar.gz with its digest" >&2; exit 1; }
tar -xzf "$name.tar.gz"

# CVE-2025-26519, patched as the doctor patches it: its two files at the pinned release.
for patch in \
    0001:8f84c6c23e34c5cb839a4009537d2dbcd90bb2a42d4dd1873120449a0be7adba \
    0002:fa82af1748d279dd66b8cbff08456a54a4dde7f5ccf40741fc211f1cfa188ec3; do
    file=${name}_CVE-2025-26519_${patch%%:*}.patch
    curl -fsSL -o "$file" "https://raw.githubusercontent.com/crazywhalecc/static-php-cli/$spc_version/src/globals/patch/$file"
    printf '%s  %s\n' "${patch#*:}" "$file" | shasum -a 256 -c -
    patch -p1 -d "$name" < "$file"
done

sudo=
[ "$(id -u)" = 0 ] || sudo=sudo
cd "$name"
CC=gcc CXX=g++ AR=ar LD=ld ./configure --disable-gcc-wrapper
CC=gcc CXX=g++ AR=ar LD=ld make -j"$(getconf _NPROCESSORS_ONLN)"
CC=gcc CXX=g++ AR=ar LD=ld $sudo make install
