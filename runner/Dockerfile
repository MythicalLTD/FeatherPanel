# syntax=docker/dockerfile:1.7

# Build + runtime both on Trixie so glibc matches (Bookworm is 2.36; Trixie is 2.41).
# Unpinned `rust:slim` already builds against Trixie/newer — shipping that binary
# into `debian:bookworm-slim` caused: version `GLIBC_2.38' not found.
FROM --platform=$BUILDPLATFORM rust:slim-trixie AS dependencies

WORKDIR /build
ARG TARGETARCH
ARG TARGETVARIANT

COPY setup-target.sh /usr/local/bin/setup-rust-target
RUN sh /usr/local/bin/setup-rust-target

# Copy manifests
COPY Cargo.toml Cargo.lock ./

# Keep compiled dependencies in a layer that registry and GitHub caches can export.
RUN mkdir -p src && \
    printf "fn main() {}\n" > src/main.rs && \
    cargo build --release --locked && \
    cargo clean --release -p async-runner && \
    rm src/main.rs

FROM dependencies AS source
COPY src ./src

FROM source AS builder
RUN cargo build --release --locked --bin async-runner && \
    cp target/*/release/async-runner /build/async-runner

FROM builder AS test
RUN cargo test --release --locked

FROM scratch AS ci
COPY --from=test /build/async-runner /

# Runtime stage
FROM debian:trixie-slim

WORKDIR /app

# Install runtime dependencies (openssl pulls the correct libssl* for the suite)
RUN apt-get update && apt-get install -y \
    ca-certificates \
    openssl \
    && rm -rf /var/lib/apt/lists/* \
    && printf '\n# Prefer IPv4 when both A and AAAA exist (container often has no IPv6 route)\nprecedence ::ffff:0:0/96 100\n' >> /etc/gai.conf

# Copy binary from builder
COPY --from=builder /build/async-runner /app/runner

# Run as root so we can write to the shared `featherpanel_logs` volume (same path as PHP backend).
RUN mkdir -p /tmp/runner-logs /var/www/html/storage/logs
RUN ! LOG_DIR=/tmp/runner-logs /app/runner >/tmp/runner-smoke.log 2>&1 \
    && grep -F 'DATABASE_URL must be set' /tmp/runner-smoke.log \
    && rm -rf /tmp/runner-smoke.log /tmp/runner-logs/*
ENV LOG_DIR=/var/www/html/storage/logs

CMD ["/app/runner"]
