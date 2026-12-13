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

# The nightly package installs feathercli-dev. Give it the plain `feathercli` name too, unless the stable
# package owns that file (a later install of the stable package replaces this link).
if [ "$name" = "feathercli-dev" ] && [ -x /usr/local/bin/feathercli-dev ]; then
  if [ -L /usr/local/bin/feathercli ] || [ ! -e /usr/local/bin/feathercli ]; then
    ln -sfn /usr/local/bin/feathercli-dev /usr/local/bin/feathercli
    echo "Linked /usr/local/bin/feathercli -> feathercli-dev"
  fi
  completions=/usr/share/bash-completion/completions
  if [ -f "$completions/feathercli-dev" ] && { [ -L "$completions/feathercli" ] || [ ! -e "$completions/feathercli" ]; }; then
    ln -sfn "$completions/feathercli-dev" "$completions/feathercli"
  fi
fi

if [ -x "/usr/local/bin/$name" ]; then
  echo "FeatherCLI installed at /usr/local/bin/$name"
  echo "Run: $name config setup"
fi

exit 0
