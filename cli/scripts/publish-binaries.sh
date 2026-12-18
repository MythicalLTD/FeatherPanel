#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."
: "${VERSION:?Set VERSION to a .NET-compatible version}"
OUT_DIR="${OUT_DIR:-dist}"
case "${PACKAGE_CHANNEL:-prod}" in
  dev) FEATHER_CHANNEL=dev ;;
  *) FEATHER_CHANNEL=stable ;;
esac
FEATHER_COMMIT="$(git rev-parse HEAD 2>/dev/null || echo unknown)"

for rid in win-x64 win-arm64 win-x86 osx-x64 osx-arm64; do
  dotnet publish FeatherCli.csproj -c Release -r "$rid" --self-contained true \
    -p:RuntimeIdentifiers="$rid" -p:Version="$VERSION" \
    -p:FeatherChannel="$FEATHER_CHANNEL" -p:FeatherCommit="$FEATHER_COMMIT" -o "$OUT_DIR/publish-$rid"

  case "$rid" in
    win-*) cp "$OUT_DIR/publish-$rid/FeatherCli.exe" "$OUT_DIR/feathercli-$rid.exe" ;;
    *) install -m 755 "$OUT_DIR/publish-$rid/FeatherCli" "$OUT_DIR/feathercli-$rid" ;;
  esac
done
