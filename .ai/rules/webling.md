---
paths:
    - "app/Services/Webling/**"
---

# Webling

- Before implementing or diagnosing the Webling integration, ask whether test endpoint and credentials are available. Validate live when API behavior is uncertain; use non-production resources only. CI and permanent tests stay deterministic with HTTP fakes.
- To fill `WeblingApiSettings` (api key, period, debit/credit accounts), run `node scripts/webling-demo-derive.mjs` (`--dry-run` / `--recreate` flags available) — it is the default; only ask the user if it fails. It accepts only `https://demo*.webling.ch`, uses Webling's published public demo login, and prints the generated demo API key for the opt-in live test. Never use it with private credentials. Screenshots land in `e2e-results/webling-demo-derive/` (gitignored). Agents: add `--no-interaction` for quiet, JSON-only output.
- Demo quirks: use the periodgroup owning the debitorcategories (not the "KMU-Kontenplan" playground); api keys cannot self-delete via API, `--recreate` deletes via the UI "..." menu; wait for the key row before counting, else duplicates get created; the demo resets itself periodically.
- Opt-in live contract test (`tests/Feature/Services/WeblingLiveSettlementTest.php`, group `live`): skipped by default; run with `WEBLING_LIVE_URL=https://demo1.webling.ch WEBLING_LIVE_API_KEY=<key> vendor/bin/pest --group=live`. Hard-guarded to `https://demo*.webling.ch` only. Public API docs live at `https://demo1.webling.ch/api/1` (and `/api`).
