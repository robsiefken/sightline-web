// What each Sightline form can do. A form that cannot run a feature hides it
// or marks it as not available in the shared UI instead of showing a failing button.

export type ScanProtocol = 'snmp' | 'lldp' | 'wmi' | 'ssh';
export type CredentialProtocol = 'snmp' | 'ssh' | 'wmi';

export interface AppCapabilities {
  form: 'node' | 'php';
  scans: {
    /** True when a live (non-demo) scan can run on this form. */
    live: boolean;
    /** Protocols that can run in a live scan on this form. Demo scans can always use all protocols. */
    protocols: ScanProtocol[];
  };
  deviceImages: boolean;
  terminals: { ssh: boolean; telnet: boolean };
  windowsActions: { power: boolean; command: boolean };
  credentialTests: { snmp: boolean; ssh: boolean; wmi: boolean };
  schedules: boolean;
  cloudSync: boolean;
  sharedContacts: boolean;
  /** True when this app can sync a local site up to the PHP web version (Node and portable apps). */
  siteSync: boolean;
  /** True when this app can run read-only subnet investigation scans (Node and portable apps). */
  subnetScan: boolean;
}

/** The Node and portable apps can run every feature. */
export const FULL_CAPABILITIES: AppCapabilities = {
  form: 'node',
  scans: { live: true, protocols: ['snmp', 'lldp', 'wmi', 'ssh'] },
  deviceImages: true,
  terminals: { ssh: true, telnet: true },
  windowsActions: { power: true, command: true },
  credentialTests: { snmp: true, ssh: true, wmi: true },
  schedules: true,
  cloudSync: true,
  sharedContacts: true,
  siteSync: true,
  subnetScan: true,
};

const ALL_PROTOCOLS: ScanProtocol[] = ['snmp', 'lldp', 'wmi', 'ssh'];

function isRecord(value: unknown): value is Record<string, unknown> {
  return !!value && typeof value === 'object' && !Array.isArray(value);
}

function bool(value: unknown, fallback: boolean): boolean {
  return typeof value === 'boolean' ? value : fallback;
}

/** Fill in missing fields from the Node defaults so an older server keeps working. */
export function normalizeCapabilities(raw: unknown): AppCapabilities {
  if (!isRecord(raw)) return FULL_CAPABILITIES;
  const scans = isRecord(raw.scans) ? raw.scans : {};
  const protocols = Array.isArray(scans.protocols)
    ? ALL_PROTOCOLS.filter((p) => (scans.protocols as unknown[]).includes(p))
    : FULL_CAPABILITIES.scans.protocols;
  const terminals = isRecord(raw.terminals) ? raw.terminals : {};
  const windowsActions = isRecord(raw.windowsActions) ? raw.windowsActions : {};
  const credentialTests = isRecord(raw.credentialTests) ? raw.credentialTests : {};
  return {
    form: raw.form === 'php' ? 'php' : 'node',
    scans: {
      live: bool(scans.live, FULL_CAPABILITIES.scans.live),
      protocols,
    },
    deviceImages: bool(raw.deviceImages, FULL_CAPABILITIES.deviceImages),
    terminals: {
      ssh: bool(terminals.ssh, FULL_CAPABILITIES.terminals.ssh),
      telnet: bool(terminals.telnet, FULL_CAPABILITIES.terminals.telnet),
    },
    windowsActions: {
      power: bool(windowsActions.power, FULL_CAPABILITIES.windowsActions.power),
      command: bool(windowsActions.command, FULL_CAPABILITIES.windowsActions.command),
    },
    credentialTests: {
      snmp: bool(credentialTests.snmp, FULL_CAPABILITIES.credentialTests.snmp),
      ssh: bool(credentialTests.ssh, FULL_CAPABILITIES.credentialTests.ssh),
      wmi: bool(credentialTests.wmi, FULL_CAPABILITIES.credentialTests.wmi),
    },
    schedules: bool(raw.schedules, FULL_CAPABILITIES.schedules),
    cloudSync: bool(raw.cloudSync, FULL_CAPABILITIES.cloudSync),
    sharedContacts: bool(raw.sharedContacts, FULL_CAPABILITIES.sharedContacts),
    siteSync: bool(raw.siteSync, FULL_CAPABILITIES.siteSync),
    subnetScan: bool(raw.subnetScan, FULL_CAPABILITIES.subnetScan),
  };
}
