# Sightline shared core

This folder is the shared module for the PHP web UI. The Windows portable app has its own copy of `core/` in its repo:

- **Portable Windows app** (`robsiefken/sightline-portable`) uses a copy of `core/` in its repo.
- **PHP website** (`robsiefken/sightline-web`) serves `core/ui` (the same built UI) and uses the same data model and API shape.
- **Site agent** is the Windows portable app. It keeps data locally and can optionally sync one site to the PHP website.

## What is in the core

| Folder | What it holds |
| --- | --- |
| `model/` | Data model types (`types.ts`), sign-in and permission types (`auth.ts`), per-form capability flags (`capabilities.ts`), private-network and hostname checks (`network.ts`), asset connection targets (`asset-target.ts`), terminal types (`terminal.ts`) and update status types (`updates.ts`). |
| `ui/` | The main React UI: all pages, components, styles and API helpers. Every form shows this same UI. |
| `status/` | Asset status logic (`asset-status.ts`: ping, then TCP fallback, then online/offline decision) and the ICMP/TCP probe helpers (`probes.ts`). |
| `discovery/` | Network discovery logic: target parsing for host, range and CIDR (`targets.ts`), SNMP vendor/device classification (`classify-snmp.ts`) and LLDP-MIB parsing and link helpers (`lldp.ts`). |
| `updates/` | Weekly update check logic: asks the app's own public GitHub repo for the latest release and compares versions (`update-check.ts`). It never installs an update. |

## Shared changes

Keep the shared model and UI code in this `core/` folder. The PHP website serves the built UI from `public/`.

Each form's README says how it builds and runs its own tests.

## Form capabilities

The shared UI calls `GET /api/capabilities` after sign-in. `model/capabilities.ts` defines `AppCapabilities` and `FULL_CAPABILITIES` (the Windows portable app). The PHP site returns its real limits (SSH live scans, device images; no terminals, Windows actions, schedules, cloud sync or Shared Contacts). The UI then hides a feature or marks it as not available instead of showing a button that always fails. `useCapabilities()` returns `FULL_CAPABILITIES` when no provider is set, so the Windows portable app and UI tests keep every control.
