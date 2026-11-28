#!/usr/bin/env bash
set -euo pipefail
export LC_ALL=C

git ls-files -s -z -- database/migrations ':(glob,icase)modules/**/database/migrations/**' |
    sha256sum | cut -d ' ' -f1
