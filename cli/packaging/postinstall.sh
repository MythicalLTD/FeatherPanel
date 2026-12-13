#!/bin/bash
set -e

case "${1:-}" in
  configure)
    ;;
  *)
    exit 0
    ;;
esac

name="${DPKG_MAINTSCRIPT_PACKAGE:-feathercli}"
if [ -x "/usr/local/bin/$name" ]; then
  echo "FeatherCLI installed at /usr/local/bin/$name"
  echo "Run: $name config setup"
fi

exit 0
