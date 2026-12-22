#!/usr/bin/env bash
#
# Adds a GitHub release to CHANGELOG.md, above the newest release.
#
# Reads RELEASE_TAG, RELEASE_DATE (ISO 8601) and RELEASE_BODY from the
# environment, and CHANGELOG for another file. The entry is inserted as text,
# and every other line of the file is left as it was. A Markdown renderer that
# rewrites the whole file adds a blank line to each older code block on every
# release.
#
# The heading follows the newest release: `## [1.2.0](<repo>/compare/1.1.0...1.2.0) - <date>`
# when that one links a compare URL, `## 1.2.0 - <date>` otherwise. An
# `## [Unreleased](<repo>/compare/1.1.0...HEAD)` heading stays on top, and its
# compare URL moves on to the new release.
#
# Each heading in the release body moves one level down (`## Added` becomes
# `### Added`), so it sits under the version heading. A line that holds only an HTML
# comment, such as the `verified-sha` pin, is left out. Code blocks stay as they are.

set -euo pipefail

changelog="${CHANGELOG:-CHANGELOG.md}"
version="$RELEASE_TAG"
date="${RELEASE_DATE%%T*}"

if awk -v plain="## ${version} - " -v linked="## [${version}](" '
    index($0, plain) == 1 || index($0, linked) == 1 { found = 1 }
    END { exit ! found }
' "$changelog"; then
    echo "${changelog} already has ${version}."
    exit 0
fi

newest="$(awk '/^## / && ! /^## \[?[Uu]nreleased\]?/ { print; exit }' "$changelog")"
unreleased="$(awk '/^## \[?[Uu]nreleased\]?/ { print; exit }' "$changelog")"

base=""
previous=""
if [[ "$newest" == "## ["*"]("*"/compare/"*")"* ]]; then
    previous="${newest#"## ["}"
    previous="${previous%%"]("*}"
    url="${newest#*"]("}"
    base="${url%%/compare/*}"
elif [[ -z "$newest" && "$unreleased" == "## [Unreleased]("*"/compare/"*"...HEAD)"* ]]; then
    url="${unreleased#*"]("}"
    url="${url%%")"*}"
    base="${url%%/compare/*}"
    previous="${url#*/compare/}"
    previous="${previous%...HEAD}"
fi

if [ -n "$base" ]; then
    heading="## [${version}](${base}/compare/${previous}...${version}) - ${date}"
else
    heading="## ${version} - ${date}"
fi

new_unreleased=""
if [[ "$unreleased" == "## [Unreleased]("*"/compare/"*"...HEAD)"* ]]; then
    url="${unreleased#*"]("}"
    url="${url%%")"*}"
    new_unreleased="## [Unreleased](${url%%/compare/*}/compare/${version}...HEAD)"
fi

body="${RELEASE_BODY//$'\r'/}"
body="${body%"${body##*[![:space:]]}"}"
body="$(printf '%s\n' "$body" | awk '
    /^[[:space:]]*(```|~~~)/ { fence = ! fence }
    ! fence && /^[[:space:]]*<!--[^>]*-->[[:space:]]*$/ { next }
    ! fence && /^#+ / && ! /^###### / { $0 = "#" $0 }
    { print }
')"
body="${body#"${body%%[![:space:]]*}"}"

entry="$(mktemp)"
trap 'rm -f "$entry" "$changelog.tmp"' EXIT
if [ -n "$body" ]; then
    printf '%s\n\n%s\n' "$heading" "$body" > "$entry"
else
    printf '%s\n' "$heading" > "$entry"
fi

awk -v entry="$entry" -v new_unreleased="$new_unreleased" '
    /^## \[?[Uu]nreleased\]?/ && ! seen_unreleased {
        seen_unreleased = 1
        if (new_unreleased != "") {
            print new_unreleased
            next
        }
    }
    ! inserted && /^## / && ! /^## \[?[Uu]nreleased\]?/ {
        while ((getline line < entry) > 0) print line
        print ""
        inserted = 1
    }
    { print }
    END {
        if (! inserted) {
            print ""
            while ((getline line < entry) > 0) print line
        }
    }
' "$changelog" > "$changelog.tmp"

mv "$changelog.tmp" "$changelog"
