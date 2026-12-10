#!/usr/bin/env bash
# build-base-box.sh - Build an Ubuntu 22.04 VirtualBox base box for this machine's architecture
# (arm64 or amd64), using ubuntu-22.04.pkr.hcl.
set -euo pipefail

usage() {
  cat >&2 <<EOF
Usage: $0 [-k] [-a] [-p VERSION]
  -k  On failure, leave the VM running for debugging instead of deleting it
  -a  Add the finished box to Vagrant as ubuntu-22.04-local
  -p  Publish the box to Cloudflare R2 with push-to-r2.sh under this version, e.g. 2026.10.061530
EOF
  exit 1
}

SCRIPT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
BOX_NAME=${BOX_NAME:-SubmittyBot/ubuntu22-base}
ON_ERROR=cleanup; ADD_BOX=false; PUBLISH_VERSION=""
while getopts "kap:h" opt; do
  case $opt in
    k) ON_ERROR=abort ;; a) ADD_BOX=true ;; p) PUBLISH_VERSION=$OPTARG ;;
    *) usage ;;
  esac
done

# VirtualBox only runs guests of the host's architecture, so build for this machine's.
case $(uname -m) in
  arm64|aarch64) ARCH=arm64 ;;
  x86_64|amd64) ARCH=amd64 ;;
  *) echo "Error: unsupported architecture $(uname -m); only arm64 and amd64 are supported" >&2; exit 1 ;;
esac

command -v packer >/dev/null || {
  echo "Error: packer is not installed. See https://developer.hashicorp.com/packer/install" >&2
  exit 1
}
if ! command -v VBoxManage >/dev/null && [[ ! -x "${VBOX_INSTALL_PATH:-/c/Program Files/Oracle/VirtualBox}/VBoxManage.exe" ]]; then
  echo "Error: VirtualBox is not installed" >&2
  exit 1
fi
# Check publishing prerequisites now rather than after a 30+ minute build.
if [[ -n $PUBLISH_VERSION ]]; then
  : "${R2_ACCOUNT_ID:?not set}" "${R2_ACCESS_KEY_ID:?not set}" "${R2_SECRET_ACCESS_KEY:?not set}"
  : "${R2_BUCKET:?not set}" "${R2_PUBLIC_BASE_URL:?not set}"
  for cmd in aws jq; do
    command -v "$cmd" >/dev/null || { echo "Error: $cmd is not installed (needed to publish)" >&2; exit 1; }
  done
fi

# Packer is a native binary, so on Git Bash it needs Windows-style paths.
native_path() {
  if command -v cygpath >/dev/null; then cygpath -m "$1"; else echo "$1"; fi
}

BOX_FILE=$SCRIPT_DIR/output/ubuntu-22.04-$ARCH-virtualbox.box
mkdir -p "$(dirname "$BOX_FILE")"
rm -f "$BOX_FILE"
TEMPLATE=$(native_path "$SCRIPT_DIR/ubuntu-22.04.pkr.hcl")

echo "==> Installing Packer plugins..."
packer init "$TEMPLATE"

echo "==> Building $ARCH box (the unattended install takes 15-30 minutes)..."
# Packer's working directory holds the VM and export; keep it next to the template.
cd "$SCRIPT_DIR"
packer build -force -on-error="$ON_ERROR" -var "arch=$ARCH" -var "output_box=$(native_path "$BOX_FILE")" "$TEMPLATE"

echo
echo "Done: $BOX_FILE"

if $ADD_BOX; then
  vagrant box add --force --name ubuntu-22.04-local "$(native_path "$BOX_FILE")"
  echo "Use it with: VAGRANT_BOX=ubuntu-22.04-local vagrant up"
fi

if [[ -n $PUBLISH_VERSION ]]; then
  echo "==> Publishing to R2 as $BOX_NAME $PUBLISH_VERSION ($ARCH)..."
  bash ./push-to-r2.sh -f "$BOX_FILE" -n "$BOX_NAME" -a "$ARCH" -v "$PUBLISH_VERSION"
elif ! $ADD_BOX; then
  cat <<EOF

Try it locally:
  vagrant box add --name ubuntu-22.04-local "$BOX_FILE"
  VAGRANT_BOX=ubuntu-22.04-local vagrant up

Publish it by re-running with -p <version>.
EOF
fi
