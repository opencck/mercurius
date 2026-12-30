#!/bin/bash
# What the sandbox runs as `node`, `npm`, `npx` and `corepack`: picks the version of Node for the folder of the command.
# The version: MERCURIUS_NODE of the command, else the nearest .node-version or .nvmrc upwards, else the version of
# the image. Versions are taken from the image and from the home of who runs the command — never from the folder of
# the file — and the root of the image's versions is found by the place of this script, not by the environment.
# spec: brief/agent-loop.md#версии-nodejs
set -u

self=$(readlink -f -- "$0") || exit 126
root=$(dirname -- "$(dirname -- "$self")")
tool=${0##*/}
case "$tool" in
    node|npm|npx|corepack) ;;
    # asked by node-install: which version this folder gets and what named it, nothing is run
    node-which) ;;
    *) echo "node: $tool is not a tool of Node" >&2; exit 126 ;;
esac

default="$root/default"
default_version=$(head -c 32 -- "$default/VERSION" 2>/dev/null | tr -d '\r\n')
home=${HOME:-}

# The version asked for and the name of what asked (never its path or its text: both may be foreign).
spec=${MERCURIUS_NODE:-}
source=MERCURIUS_NODE
if [ -z "$spec" ]; then
    source=
    dir=$PWD
    while [ -n "$dir" ]; do
        for name in .node-version .nvmrc; do
            # a regular file only: a FIFO would hang the command, /dev/stdin would eat its input
            if [ -f "$dir/$name" ] && [ -r "$dir/$name" ]; then
                spec=$(head -c 65 -- "$dir/$name" 2>/dev/null | tr -d '\000\r' | head -n 1)
                spec=${spec#"${spec%%[![:space:]]*}"}
                spec=${spec%"${spec##*[![:space:]]}"}
                source=$name
                break 2
            fi
        done
        dir=${dir%/*}
    done
fi

chosen=$default
version=$default_version
if [ -n "$source" ] && [ "$spec" != 'lts/*' ]; then
    if ! [[ $spec =~ ^v?[0-9]{1,3}(\.[0-9]{1,3}){0,2}$ ]]; then
        echo "node: $source does not name a version (a number like 22 or 22.19.0)" >&2
        exit 127
    fi
    want=${spec#v}
    best=
    for candidate in "$default_version" "$home"/.node/v*/; do
        candidate=${candidate%/}
        candidate=${candidate##*/}
        [[ $candidate =~ ^v[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}$ ]] || continue
        case "${candidate#v}." in
            "$want".*) ;;
            *) continue ;;
        esac
        if [ "$candidate" != "$default_version" ] && { [ -z "$home" ] || [ ! -x "$home/.node/$candidate/bin/node" ]; }; then
            continue
        fi
        if [ -z "$best" ] || [ "$(printf '%s\n%s\n' "$best" "$candidate" | sort -V | tail -n 1)" = "$candidate" ]; then
            best=$candidate
        fi
    done
    if [ -z "$best" ]; then
        echo "Node $want is not installed here: run \"node-install $want\"" >&2
        exit 127
    fi
    version=$best
    [ "$best" = "$default_version" ] || chosen="$home/.node/$best"
fi

if [ "$tool" = node-which ]; then
    printf '%s %s\n' "$version" "${source:-image}"
    exit 0
fi

# A package that asks for another Node: say how to get it. Only a number goes into the words — the text of the
# package is foreign. Whatever goes wrong here is left to npm.
if { [ "$tool" = npm ] || [ "$tool" = npx ]; } && [ -f package.json ] && [ -r package.json ] \
    && [ "$(wc -c < package.json 2>/dev/null || echo 9999999)" -le 1048576 ] && grep -q '"engines"' package.json 2>/dev/null; then
    major=$(timeout 5 "$chosen/bin/node" -e '
        const semver = require(process.argv[1]);
        const range = JSON.parse(require("fs").readFileSync("package.json", "utf8")).engines?.node;
        if (typeof range === "string" && range.length <= 200 && semver.validRange(range) && !semver.satisfies(process.version, range)) {
            const min = semver.minVersion(range);
            if (min) console.log(min.major);
        }
    ' "$chosen/lib/node_modules/npm/node_modules/semver" 2>/dev/null) || major=
    if [[ $major =~ ^[0-9]{1,3}$ ]]; then
        echo "node: this package asks for another Node (major $major), this one is $version: run \"node-install $major\", then write $major into .nvmrc here" >&2
    fi
fi

if [ ! -x "$chosen/bin/$tool" ]; then
    echo "node: Node $version comes without $tool" >&2
    exit 127
fi
# The ceiling of a daemon counts addresses; V8 reserves gigabytes it never uses and would fall under it. Where the
# ceiling is hard (SANDBOX_COMMAND_MEMORY of the owner) it stays.
ulimit -S -v unlimited 2>/dev/null
PATH="$chosen/bin:$PATH" exec "$chosen/bin/$tool" "$@"
