#!/bin/sh
set -eu

# Keep rustc on the build host; QEMU only runs the compiled tests.
native_arch="$(dpkg --print-architecture)"
case "${TARGETARCH}/${TARGETVARIANT:-}" in
    amd64/*)
        deb_arch=amd64
        gnu_arch=x86_64-linux-gnu
        rust_target=x86_64-unknown-linux-gnu
        emulator=x86_64
        ;;
    arm64/*)
        deb_arch=arm64
        gnu_arch=aarch64-linux-gnu
        rust_target=aarch64-unknown-linux-gnu
        emulator=aarch64
        ;;
    386/*)
        deb_arch=i386
        gnu_arch=i686-linux-gnu
        multiarch=i386-linux-gnu
        rust_target=i686-unknown-linux-gnu
        emulator=i386
        ;;
    arm/v7)
        deb_arch=armhf
        gnu_arch=arm-linux-gnueabihf
        rust_target=armv7-unknown-linux-gnueabihf
        emulator=arm
        ;;
    *)
        echo "Unsupported platform: ${TARGETARCH}/${TARGETVARIANT:-}" >&2
        exit 1
        ;;
esac
multiarch="${multiarch:-$gnu_arch}"
mkdir -p .cargo
printf '[build]\ntarget = "%s"\n' "$rust_target" > .cargo/config.toml
set -- pkg-config cmake "libssl-dev:$deb_arch"
if [ "$deb_arch" != "$native_arch" ]; then
    dpkg --add-architecture "$deb_arch"
    cc_key="$(echo "$rust_target" | tr '-' '_')"
    set -- "$@" "gcc-$gnu_arch" "libc6-dev-$deb_arch-cross" qemu-user
    printf '\n[target.%s]\nlinker = "%s-gcc"\nrunner = "qemu-%s"\n' "$rust_target" "$gnu_arch" "$emulator" >> .cargo/config.toml
    printf '\n[env]\nCC_%s = "%s-gcc"\nPKG_CONFIG_ALLOW_CROSS = "1"\nPKG_CONFIG_LIBDIR = "/usr/lib/%s/pkgconfig"\n' "$cc_key" "$gnu_arch" "$multiarch" >> .cargo/config.toml
    rustup target add "$rust_target"
fi
apt-get update
apt-get install -y --no-install-recommends "$@"
rm -rf /var/lib/apt/lists/*
