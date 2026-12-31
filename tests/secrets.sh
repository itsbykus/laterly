#!/usr/bin/env bash
# Run before every commit and push: bash tests/secrets.sh
# Checks every file git would publish for secrets, real addresses and databases.
set -euo pipefail
cd "$(dirname "$0")/.."

mapfile -t FILES < <(git ls-files --cached --others --exclude-standard | grep -v '^LICENSE$')
[ "${#FILES[@]}" -gt 0 ] || { echo "Dosya bulunamadı."; exit 1; }
STATUS=0

if printf '%s\n' "${FILES[@]}" | grep -E '(^|/)\.env($|\.)|\.sqlite|\.log$|(^|/)(backups|dev-mail)/|\.(pem|key)$|master-prompt' | grep -v '^\.env\.example$'; then
    echo "Yukarıdaki dosyalar yayımlanmamalı."; STATUS=1
fi
# Mail service, GitHub and cloud tokens, private keys, 32-byte base64 values
if grep -nE 'xkeysib-[A-Za-z0-9-]{16,}|re_[A-Za-z0-9_]{16,}|gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{10,}|AKIA[0-9A-Z]{16}|-----BEGIN [A-Z ]*PRIVATE KEY|(^|[^A-Za-z0-9+/])[A-Za-z0-9+/]{43}=' "${FILES[@]}"; then
    echo "Yukarıdaki satırlar gizli değere benziyor."; STATUS=1
fi
if grep -noE '[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}' "${FILES[@]}" | grep -viE '@([a-z0-9-]+\.)*example\.com$'; then
    echo "Yalnızca example.com adresleri kullanılmalı."; STATUS=1
fi
[ "$STATUS" -eq 0 ] && echo "Tarama temiz: ${#FILES[@]} dosya."
exit "$STATUS"
