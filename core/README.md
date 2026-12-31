# Sightline shared core

This folder is the one shared module for all Sightline forms:

- **Node app** (`robsiefken/sightline`) uses `core/` directly.
- **Portable Windows app** (`robsiefken/sightline-portable`) uses a copy of `core/` in its repo and puts the Node server and `core/` into one `Sightline.exe`.
- **PHP website** (`robsiefken/sightline-web`) serves `core/ui` (the same built UI) and uses the same data model and API shape. Its site agent runs the shared ping and LLDP code.
- **Site agent** (`robsiefken/sightline-agent`) uses `core/status`, `core/discovery` and `core/model`.

## What is in the core

| Folder | What it holds |
| --- | --- |
| `model/` | Data model types (`types.ts`), sign-in and permission types (`auth.ts`), per-form capability flags (`capabilities.ts`), private-network and hostname checks (`network.ts`), asset connection targets (`asset-target.ts`), terminal types (`terminal.ts`) and update status types (`updates.ts`). |
| `ui/` | The main React UI: all pages, components, styles and API helpers. Every form shows this same UI. |
| `status/` | Asset status logic (`asset-status.ts`: ping, then TCP fallback, then online/offline decision) and the ICMP/TCP probe helpers (`probes.ts`). |
| `discovery/` | Network discovery logic: target parsing for host, range and CIDR (`targets.ts`), SNMP vendor/device classification (`classify-snmp.ts`) and LLDP-MIB parsing and link helpers (`lldp.ts`). |
| `updates/` | Weekly update check logic: asks the app's own public GitHub repo for the latest release and compares versions (`update-check.ts`). It never installs an update. |

## Rule: change shared logic once

Make every change to the shared model, UI, ping/status logic, discovery logic or update check in this `core/` folder of `robsiefken/sightline`. Do not edit `core/` in the other repos by hand.

Then run the sync script to copy `core/` into each other checkout:

```bash
node scripts/sync-core.mjs ../sightline-portable ../sightline-web ../sightline-agent
```

The script copies this `core/` folder over `<repo>/core` and prints what changed. Commit and push each repo. The optional GitHub workflow `.github/workflows/sync-core.yml` does the same on every push to `main` when Rob adds a `CORE_SYNC_TOKEN` secret with write access to the other repos.

## Build and test

The Node app uses `core/` directly:

```bash
npm run typecheck
npm run build
npm test
```

Each form's README says how it builds and runs its own tests.

## Form capabilities

The shared UI calls `GET /api/capabilities` after sign-in. `model/capabilities.ts` defines `AppCapabilities` and `FULL_CAPABILITIES` (the Node app). The PHP site returns its real limits (SSH live scans, device images; no terminals, Windows actions, schedules, cloud sync or Shared Contacts). The UI then hides a feature or marks it as not available instead of showing a button that always fails. `useCapabilities()` returns `FULL_CAPABILITIES` when no provider is set, so the Node app and UI tests keep every control.
