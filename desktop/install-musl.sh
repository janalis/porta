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
# doctor would. Wherever the doctor would decide otherwise, it is left to the doctor.
set -eu

spc_version=$1
here=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd -P)

# What static-php-cli 2.8.5's doctor installs: another release may want another musl, and the
# musl-cross toolchain it fetches must match. Bump both together, after reading its doctor.
case $spc_version in
    2.8.5) ;;
    *) echo "install-musl: written for static-php-cli 2.8.5's musl; check $spc_version's doctor" >&2; exit 2 ;;
esac
name=musl-1.2.5
sum=a9a118bbe84d8764da0ea0d28b3ab3fae8477fc7e4085d90102b8596fc7c75e4

# Left to the doctor: a host with a musl loader already (a musl distribution, or one installed),
# where it installs nothing or only finishes the job; a toolchain or libc chosen by hand, which
# it may not want musl for at all; a bare host, which it gives a compiler first.
if [ -e "/lib/ld-musl-$(uname -m).so.1" ] || [ -n "${SPC_TOOLCHAIN:-}${SPC_LIBC:-}${SPC_TARGET:-}" ]; then
    exit 0
fi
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
    if ! curl -fsSL --connect-timeout 20 --max-time 300 -o "$name.tar.gz" "$url"; then
        echo "install-musl: $url did not answer" >&2
    elif [ "$(shasum -a 256 "$name.tar.gz" | cut -d' ' -f1)" = "$sum" ]; then
        echo "install-musl: $name from $url"
        break
    else
        # Another tarball under the same name: worth a look, never taken.
        echo "install-musl: $url served $(shasum -a 256 "$name.tar.gz" | cut -d' ' -f1), not $sum" >&2
    fi
    rm -f "$name.tar.gz"
done
[ -f "$name.tar.gz" ] || { echo "install-musl: no source gave $name.tar.gz with its digest" >&2; exit 1; }
tar -xzf "$name.tar.gz"

# CVE-2025-26519, patched as the doctor patches it: musl's own two fixes, the files
# static-php-cli 2.8.5 ships (src/globals/patch), kept here so that nothing more is fetched.
for file in "$here"/musl-patches/"${name}"_CVE-2025-26519_000[12].patch; do
    patch -p1 -d "$name" < "$file"
done

sudo=
[ "$(id -u)" = 0 ] || sudo=sudo
cd "$name"
CC=gcc CXX=g++ AR=ar LD=ld ./configure --disable-gcc-wrapper
CC=gcc CXX=g++ AR=ar LD=ld make -j"$(getconf _NPROCESSORS_ONLN)"
CC=gcc CXX=g++ AR=ar LD=ld $sudo make install
