#!/usr/bin/env bash
# push-to-r2.sh - Publish a VirtualBox Vagrant box to Cloudflare R2 and update its metadata.json catalog.
# The catalog keeps the newest 3 versions; older ones are deleted.
#
# Required environment variables:
#   R2_ACCOUNT_ID         Cloudflare account ID
#   R2_ACCESS_KEY_ID      R2 API token access key (Object Read & Write on the bucket)
#   R2_SECRET_ACCESS_KEY  R2 API token secret
#   R2_BUCKET             Bucket name
#   R2_PUBLIC_BASE_URL    Public URL of the bucket, e.g. https://boxes.submitty.org
#
# Requires: aws (CLI v2), jq
set -euo pipefail

usage() {
  cat >&2 <<EOF
Usage: $0 -f BOX_FILE -v VERSION [-n BOX_NAME] [-a ARCH]
  -f  Path to the .box file
  -v  Box version, e.g. 24.05.00.2405260215
  -n  Box name (default: SubmittyBot/ubuntu22-dev)
  -a  Architecture (default: amd64)
EOF
  exit 1
}

KEEP=3
BOX_FILE=""; VERSION=""; BOX_NAME="SubmittyBot/ubuntu22-dev"; ARCH="amd64"
while getopts "f:v:n:a:h" opt; do
  case $opt in
    f) BOX_FILE=$OPTARG ;; v) VERSION=$OPTARG ;; n) BOX_NAME=$OPTARG ;; a) ARCH=$OPTARG ;; *) usage ;;
  esac
done
[[ -n $BOX_FILE && -n $VERSION ]] || usage
[[ -f $BOX_FILE ]] || { echo "Error: no such file: $BOX_FILE" >&2; exit 1; }
: "${R2_ACCOUNT_ID:?not set}" "${R2_ACCESS_KEY_ID:?not set}" "${R2_SECRET_ACCESS_KEY:?not set}"
: "${R2_BUCKET:?not set}" "${R2_PUBLIC_BASE_URL:?not set}"
for cmd in aws jq; do
  command -v "$cmd" >/dev/null || { echo "Error: $cmd is not installed" >&2; exit 1; }
done

TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT

# Credentials in the environment take precedence over ~/.aws.
export AWS_ACCESS_KEY_ID="$R2_ACCESS_KEY_ID" AWS_SECRET_ACCESS_KEY="$R2_SECRET_ACCESS_KEY" AWS_DEFAULT_REGION=auto
# Recent AWS CLI versions send extra checksums by default; limit them to when required for R2 compatibility.
export AWS_REQUEST_CHECKSUM_CALCULATION=when_required AWS_RESPONSE_CHECKSUM_VALIDATION=when_required
s3() { aws --endpoint-url "https://${R2_ACCOUNT_ID}.r2.cloudflarestorage.com" s3 "$@"; }

BOX_KEY="$BOX_NAME/$VERSION/virtualbox-$ARCH.box"
META_KEY="$BOX_NAME/metadata.json"
BOX_URL="${R2_PUBLIC_BASE_URL%/}/$BOX_KEY"

echo "==> Computing SHA-256 of $BOX_FILE (this takes a while for large boxes)..."
if [[ "$(uname -s)" == MINGW* || "$(uname -s)" == MSYS* ]] && command -v certutil >/dev/null; then
  # Git Bash's sha256sum goes through MSYS's POSIX I/O emulation, which is
  # drastically slower than a native read on large files. certutil calls
  # straight into Windows and is over an order of magnitude faster here.
  CHECKSUM=$(certutil -hashfile "$BOX_FILE" SHA256 | sed -n '2p' | tr -d ' \r')
elif command -v sha256sum >/dev/null; then
  CHECKSUM=$(sha256sum "$BOX_FILE" | awk '{print $1}')
else
  CHECKSUM=$(shasum -a 256 "$BOX_FILE" | awk '{print $1}')
fi
echo "    sha256: $CHECKSUM"

echo "==> Uploading box to s3://$R2_BUCKET/$BOX_KEY ..."
s3 cp "$BOX_FILE" "s3://$R2_BUCKET/$BOX_KEY" --content-type application/octet-stream

echo "==> Updating $META_KEY ..."
if ! s3 cp "s3://$R2_BUCKET/$META_KEY" "$TMP/metadata.json" >/dev/null 2>&1; then
  echo "    no existing catalog, creating a new one"
  echo '{"versions": []}' > "$TMP/metadata.json"
fi

# Add this box to its version (replacing any earlier upload for the same architecture), sort versions oldest first.
jq --arg name "$BOX_NAME" --arg v "$VERSION" --arg a "$ARCH" --arg url "$BOX_URL" --arg sum "$CHECKSUM" '
  .name = $name
  | if any(.versions[]; .version == $v) then . else .versions += [{version: $v, providers: []}] end
  | (.versions[] | select(.version == $v) | .providers) |= map(select(.architecture != $a)) + [{
      name: "virtualbox", architecture: $a, default_architecture: ($a == "amd64"),
      url: $url, checksum_type: "sha256", checksum: $sum}]
  | .versions |= sort_by(.version | split(".") | map(tonumber? // 0))
' "$TMP/metadata.json" > "$TMP/all.json"

# Keep the newest versions; the catalog is uploaded first so it never points at a deleted box.
jq --argjson k "$KEEP" '.versions |= .[-$k:]' "$TMP/all.json" > "$TMP/final.json"
s3 cp "$TMP/final.json" "s3://$R2_BUCKET/$META_KEY" --content-type application/json --cache-control "public, max-age=300"

jq -r --argjson k "$KEEP" '.versions[:-$k][].version' "$TMP/all.json" |
  while IFS= read -r old; do
    echo "==> Pruning old version $old ..."
    s3 rm "s3://$R2_BUCKET/$BOX_NAME/$old/" --recursive
  done

echo
echo "Done. Versions now in catalog:"
jq -r '.versions[].version' "$TMP/final.json" | sed 's/^/  /'
