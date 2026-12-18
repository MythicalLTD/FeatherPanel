# FeatherPanel on a Linux VM

Use the all-in-one image on Linux hosts with Docker or another OCI-compatible runtime. The image includes the PHP backend, Next.js frontend, async runner, MCP server, MariaDB and Redis.

| CPU | Container platform |
| --- | --- |
| x86-64 | `linux/amd64` |
| ARM64 | `linux/arm64` |
| 32-bit x86 | `linux/386` |
| ARMv7 (armhf) | `linux/arm/v7` |

Docker selects the matching image from the tag. Use `latest` or a version tag for stable, and `dev` for builds from `develop`.

Set `FEATHERPANEL_ADMIN_PASSWORD` before first start to create the initial admin account. From the repository root:

```bash
export FEATHERPANEL_OCI_IMAGE=ghcr.io/mythicalltd/featherpanel-oci:latest
docker compose -f deploy/oci/docker-compose.yml pull
docker compose -f deploy/oci/docker-compose.yml up -d --no-build
```

On 32-bit hosts, use this all-in-one deployment rather than the root Compose stack or the standard installer. The root stack uses an upstream MariaDB container that does not publish 32-bit images. The all-in-one image uses MariaDB from Debian instead. On 32-bit x86, Next.js serves original images rather than optimizing them on the server.

For 32-bit x86 containers, use an up-to-date Docker Engine. [Docker 29.4.2 blocks networking for some 32-bit programs](https://docs.docker.com/engine/release-notes/29/#2942); Docker 29.4.3 restored compatibility.

[FeatherCLI installation](../../cli/README.md) is separate. Its Windows and macOS installers can put both the stable and development commands on your PATH.

The MCP endpoint is `/mcp`. Set `MCP_PUBLIC_URL` to the public panel origin if the proxy does not pass the public host and scheme. Set `ENABLE_MCP=false` to disable the service.
