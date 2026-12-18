#!/usr/bin/env bash
set -euo pipefail

case "${1:-stable}" in
  stable) command_name=feathercli; release=latest/download ;;
  dev) command_name=feathercli-dev; release=download/featherpanel-nightly ;;
  *) echo "Usage: $0 [stable|dev]" >&2; exit 2 ;;
esac

os="$(uname -s)"
arch="$(uname -m)"
if [[ "$os" = Linux && "$(getconf LONG_BIT 2>/dev/null || true)" = 32 ]]; then
  case "$arch" in
    aarch64|arm64) arch=armv7l ;;
    x86_64) arch=i686 ;;
  esac
fi

case "$os:$arch" in
  Darwin:x86_64) rid=osx-x64 ;;
  Darwin:arm64) rid=osx-arm64 ;;
  Linux:x86_64) rid=linux-x64 ;;
  Linux:aarch64|Linux:arm64) rid=linux-arm64 ;;
  Linux:armv7l|Linux:armv8l) rid=linux-arm ;;
  *) echo "No FeatherCLI binary for $os $arch." >&2; exit 1 ;;
esac

bin_dir="$HOME/.local/bin"
mkdir -p "$bin_dir"
download="$(mktemp "$bin_dir/.feathercli.XXXXXX")"
trap 'rm -f "$download"' EXIT
curl --fail --silent --show-error --location \
  "https://github.com/mythicalltd/featherpanel/releases/$release/feathercli-$rid" \
  --output "$download"
chmod 755 "$download"
mv -f "$download" "$bin_dir/$command_name"

# shellcheck disable=SC2016 # Expand HOME and PATH when the profile is sourced.
path_line='case ":$PATH:" in *":$HOME/.local/bin:"*) ;; *) export PATH="$HOME/.local/bin:$PATH" ;; esac'
login_shell="${SHELL:-/bin/sh}"
case "${login_shell##*/}" in
  fish)
    # shellcheck disable=SC2016
    fish -c 'fish_add_path "$HOME/.local/bin"'
    ;;
  *)
    case "${login_shell##*/}" in
      zsh) profiles=("${ZDOTDIR:-$HOME}/.zshrc") ;;
      bash)
        profiles=("$HOME/.bashrc" "$HOME/.profile")
        if [[ -f "$HOME/.bash_profile" ]]; then
          profiles[1]="$HOME/.bash_profile"
        elif [[ -f "$HOME/.bash_login" ]]; then
          profiles[1]="$HOME/.bash_login"
        fi
        ;;
      *) profiles=("$HOME/.profile") ;;
    esac
    for profile in "${profiles[@]}"; do
      if ! grep -Fxq "$path_line" "$profile" 2>/dev/null; then
        printf '\n%s\n' "$path_line" >> "$profile"
      fi
    done
    ;;
esac

printf 'Installed %s. Open a new terminal, or run %s directly.\n' "$command_name" "$bin_dir/$command_name"
