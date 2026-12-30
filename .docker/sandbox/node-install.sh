#!/bin/bash
# Another version of Node for who runs it: into $HOME/.node, counted in the quota of that home. Without arguments it
# tells which version the folder gets and how to choose one. The archive comes from nodejs.org (or the mirror the image
# names in the file `mirror` next to the versions — never from the environment) and is taken only with the sum
# published there. What the answers of the mirror say is checked before it becomes a part of a path.
# spec: brief/agent-loop.md#версии-nodejs
set -u

self=$(readlink -f -- "$0") || exit 126
root=$(dirname -- "$(dirname -- "$self")")
home=${HOME:-}
default_version=$(head -c 32 -- "$root/default/VERSION" 2>/dev/null | tr -d '\r\n')
store="$home/.node"

usage() {
    echo 'usage: node-install            which Node this folder gets, what is installed' >&2
    echo '       node-install 22         install the newest 22 (also 22.19 or 22.19.0)' >&2
    echo '       node-install --remove 22.19.0' >&2
    exit 2
}

installed() {
    local dir name
    for dir in "$store"/v*/; do
        name=${dir%/}
        name=${name##*/}
        [[ $name =~ ^v[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}$ ]] && [ -x "$store/$name/bin/node" ] && printf '%s\n' "$name"
    done | sort -V -r
}

status() {
    local which error list name
    which=$("$root/shim/node-which" 2>/dev/null) || which=
    if [ -n "$which" ]; then
        case "${which#* }" in
            image) echo "Node here: ${which%% *} (the version of the image)" ;;
            MERCURIUS_NODE) echo "Node here: ${which%% *} (named by MERCURIUS_NODE)" ;;
            *) echo "Node here: ${which%% *} (named by ${which#* }, the nearest from this folder upwards)" ;;
        esac
    else
        error=$("$root/shim/node-which" 2>&1 >/dev/null | head -n 1)
        echo "Node here: none — $error"
    fi
    list="$default_version (image)"
    while IFS= read -r name; do
        [ -n "$name" ] && list="$list, $name"
    done < <(installed)
    echo "Installed: $list"
    echo 'Another version: node-install 22   (or 22.19, or 22.19.0) — it goes into ~/.node and counts in the quota of this folder'
    echo 'Choose it for a folder: echo 22 > .nvmrc   (.node-version works too; the nearest file upwards names the version)'
    echo 'Choose it for one command: MERCURIUS_NODE=22 npm test'
    echo 'Remove: node-install --remove 22.19.0'
}

fail() {
    echo "node-install: $1" >&2
    exit 1
}

[ -n "$home" ] && [ -d "$home" ] || fail 'no home folder'

if [ $# -eq 0 ] || [ "$1" = -h ] || [ "$1" = --help ]; then
    status
    exit 0
fi

if [ "$1" = --remove ]; then
    [ $# -eq 2 ] && [[ $2 =~ ^v?[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}$ ]] || usage
    target="$store/v${2#v}"
    [ -d "$target" ] && [ ! -L "$target" ] || fail "Node v${2#v} is not installed here"
    rm -rf -- "$target" || fail 'it could not be removed'
    echo "Node v${2#v} is removed"
    exit 0
fi

[ $# -eq 1 ] && [[ $1 =~ ^v?[0-9]{1,3}(\.[0-9]{1,3}){0,2}$ ]] || usage
want=${1#v}

mirror=https://nodejs.org/dist
if [ -f "$root/mirror" ]; then
    mirror=$(head -c 512 -- "$root/mirror" | tr -d '\r' | head -n 1)
    mirror=${mirror%/}
fi
case "$mirror" in
    https://*) proto='=https' ;;
    file://*) proto='=file' ;;
    *) fail 'the mirror of the image is not an https address' ;;
esac

case "$(uname -m)" in
    x86_64) arch=x64 ;;
    aarch64|arm64) arch=arm64 ;;
    *) fail "no Node is published for $(uname -m)" ;;
esac

# no ~/.curlrc (--disable goes first): the home of a project is its repository, the file may be foreign and turn off
# the check of TLS; the same of the variables that change whom TLS trusts and what tar runs
unset CURL_CA_BUNDLE SSL_CERT_FILE SSL_CERT_DIR TAR_OPTIONS CURL_HOME
fetch() {
    curl --disable --silent --show-error --fail --proto "$proto" --proto-redir "$proto" --max-time "$3" --max-filesize "$4" --output "$2" -- "$1"
}

mkdir -p -- "$store" || fail 'the folder of versions could not be made'
# the home of a project is its repository: the versions are nobody's change there and go into no snapshot
[ -e "$store/.gitignore" ] || echo '*' > "$store/.gitignore"
tmp=$(mktemp -d "$store/.tmp.XXXXXX") || fail 'no temporary folder'
trap 'rm -rf -- "$tmp"' EXIT

IFS=. read -r major minor patch <<< "$want"
if [ -n "${patch:-}" ]; then
    base="$mirror/v$want"
elif [ -n "${minor:-}" ]; then
    fetch "$mirror/index.json" "$tmp/index" 60 8388608 || fail 'the list of versions did not come'
    found=$(grep -o '"version":"v[0-9]\{1,3\}\.[0-9]\{1,3\}\.[0-9]\{1,3\}"' "$tmp/index" | cut -d'"' -f4 | grep "^v$major\.$minor\." | sort -V | tail -n 1)
    [[ $found =~ ^v[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}$ ]] || fail "there is no Node $want"
    base="$mirror/$found"
else
    base="$mirror/latest-v$major.x"
fi

fetch "$base/SHASUMS256.txt" "$tmp/sums" 60 1048576 || fail "there is no Node $want (or the mirror does not answer)"
line=$(grep -E "^[0-9a-f]{64}  node-v[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}-linux-$arch\.tar\.xz\$" "$tmp/sums" | head -n 1)
[ -n "$line" ] || fail "the mirror names no archive of Node $want for linux-$arch"
sum=${line%% *}
archive=${line##* }
version=${archive#node-}
version=${version%-linux-*}
[[ $version =~ ^v[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}$ ]] || fail 'the mirror names a version that is not a number'
case "${version#v}." in
    "$want".*) ;;
    *) fail "the mirror answered with $version, not $want" ;;
esac

if [ "$version" = "$default_version" ]; then
    echo "Node $version is the version of the image: it is already here"
    exit 0
fi
if [ -x "$store/$version/bin/node" ]; then
    echo "Node $version is already installed"
    exit 0
fi

fetch "$base/$archive" "$tmp/archive" 600 209715200 || fail 'the archive did not come'
[ "$(sha256sum < "$tmp/archive" | cut -d' ' -f1)" = "$sum" ] || fail 'the archive does not match its published sum: nothing is installed'
mkdir -- "$tmp/v" || fail 'no temporary folder'
tar -xJ -C "$tmp/v" --strip-components=1 --no-same-owner --no-same-permissions < "$tmp/archive" || fail 'the archive could not be unpacked'
[ -x "$tmp/v/bin/node" ] || fail 'the archive holds no node'
if ! mv -T -- "$tmp/v" "$store/$version" 2>/dev/null; then
    [ -x "$store/$version/bin/node" ] || fail 'the version could not be put in place'
fi
echo "Node $version is installed. Choose it for a folder: echo ${version#v} > .nvmrc — or for one command: MERCURIUS_NODE=${version#v} node -v"
