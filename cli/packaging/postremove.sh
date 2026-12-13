#!/bin/bash
set -e

# Only on removal: on upgrade the new postinstall keeps the link.
case "${1:-}" in
  remove | purge) ;;
  *) exit 0 ;;
esac

name="${DPKG_MAINTSCRIPT_PACKAGE:-feathercli}"
if [ "$name" = "feathercli-dev" ] && [ -L /usr/local/bin/feathercli ] \
  && [ "$(readlink /usr/local/bin/feathercli)" = "/usr/local/bin/feathercli-dev" ]; then
  rm -f /usr/local/bin/feathercli
fi
completions=/usr/share/bash-completion/completions
if [ "$name" = "feathercli-dev" ] && [ -L "$completions/feathercli" ] \
  && [ "$(readlink "$completions/feathercli")" = "$completions/feathercli-dev" ]; then
  rm -f "$completions/feathercli"
fi

exit 0
