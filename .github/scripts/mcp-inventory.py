#!/usr/bin/env python3
"""Count registered MCP tools (shared by make release + mcp.yml)."""

from __future__ import annotations

import pathlib
import re
import sys


def main() -> int:
    root = pathlib.Path("src")
    if not root.is_dir():
        print(f"expected {root}/ (run from mcp/)", file=sys.stderr)
        return 1

    text = "\n".join(p.read_text(encoding="utf-8") for p in root.rglob("*.ts"))
    tools = sorted(set(re.findall(r'registerTool\(\s*["\']([^"\']+)["\']', text)))
    files = list(root.rglob("*.ts"))
    lines = sum(len(p.read_text(encoding="utf-8").splitlines()) for p in files)

    print(f"MCP tools ({len(tools)}):")
    print("\n".join(tools))
    print(f"files={len(files)} lines={lines}")

    summary = __import__("os").environ.get("GITHUB_STEP_SUMMARY")
    if summary:
        with open(summary, "a", encoding="utf-8") as out:
            out.write("## MCP inventory\n\n")
            out.write("| Metric | Count |\n|--------|------:|\n")
            out.write(f"| Tools | {len(tools)} |\n")
            out.write(f"| TypeScript files | {len(files)} |\n")
            out.write(f"| Lines (src/**/*.ts) | {lines} |\n\n")
            out.write("### Registered tools\n\n")
            for name in tools:
                out.write(f"- `{name}`\n")

    if len(tools) < 1:
        print("Expected at least one registered MCP tool", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
