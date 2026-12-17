#!/usr/bin/env sh
# Build the installable milestone-1 plugin without bundling tests or dependencies.
set -eu

plugin_dir=$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)
output=${1:-"$plugin_dir/build/bluebird-booking-2.0.0.zip"}
case "$output" in
	/*) ;;
	*) output="$(pwd)/$output" ;;
esac
if [ -e "$output" ]; then
	printf 'Refusing to overwrite %s\n' "$output" >&2
	exit 1
fi
mkdir -p -- "$(dirname -- "$output")"
temp=$(mktemp -d "${TMPDIR:-/tmp}/bluebird-booking-build.XXXXXXXX")
trap 'rm -rf -- "$temp"' EXIT HUP INT TERM
mkdir -p "$temp/bluebird-booking"
cp "$plugin_dir/bluebird-booking.php" "$plugin_dir/readme.txt" "$plugin_dir/README.md" "$temp/bluebird-booking/"
cp -R "$plugin_dir/includes" "$plugin_dir/admin" "$plugin_dir/public" "$temp/bluebird-booking/"
(cd "$temp" && zip -q -r "$output" bluebird-booking)
printf 'Created %s\n' "$output"
